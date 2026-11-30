<?php

namespace App\Platforms;

use App\Jobs\PollPlatformRegistration;
use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBindingAttempt;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Uri;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PlatformRegistration
{
    private const WINDOW_MINUTES = 5;

    public function __construct(private readonly BindPlatformAccount $binding) {}

    public function launch(Member $member, int $platformId): string
    {
        return DB::transaction(function () use ($member, $platformId): string {
            $platform = Platform::query()->available()->lockForUpdate()->findOrFail($platformId);
            $owner = Member::query()->lockForUpdate()->findOrFail($member->id);
            abort_if($owner->disabled_at !== null, 403);
            abort_if($owner->session_version !== $member->session_version, 401);

            $url = Uri::of($platform->promotion_url)->withoutQuery('db_id');
            if ($url->scheme() !== 'https') {
                return (string) $url;
            }

            if (! $platform->bindings()->whereBelongsTo($owner)->exists()) {
                $intent = $this->activeIntent($owner, $platform)->lockForUpdate()->first();
                $previous = isset($intent->platform_binding_attempt_id) ? PlatformBindingAttempt::find($intent->platform_binding_attempt_id) : null;
                if ($previous === null || $previous->status !== 'processing' || $previous->poll_until === null
                    || $previous->poll_until->lte(now()) || $previous->registration_phone !== $owner->phone) {
                    if ($previous?->status === 'processing' && $previous->poll_until !== null) {
                        $previous->fail($previous->poll_until->lte(now()) ? '5 分钟内未确认平台注册成功。' : '注册手机号已变更。');
                    }
                    $deadline = now()->addMinutes(self::WINDOW_MINUTES);
                    $attempt = PlatformBindingAttempt::create([
                        'member_id' => $owner->id, 'platform_id' => $platform->id,
                        'method' => 'automatic', 'status' => 'processing',
                        'poll_until' => $deadline, 'registration_phone' => $owner->phone,
                    ]);
                    DB::table('platform_registration_intents')->upsert([
                        'member_id' => $owner->id,
                        'platform_id' => $platform->id,
                        'expires_at' => $deadline,
                        'platform_binding_attempt_id' => $attempt->id,
                        'revoked_at' => null,
                    ], ['member_id', 'platform_id'], ['expires_at', 'platform_binding_attempt_id', 'revoked_at']);
                    PollPlatformRegistration::dispatch($attempt->id)
                        ->delay(PollPlatformRegistration::INTERVAL_SECONDS)->afterCommit();
                }
            }

            return (string) $url->withQuery([
                'bd_id' => $owner->phone, 'platform' => $platform->name,
            ]);
        }, 3);
    }

    public function received(string $phone, string $platformName): void
    {
        $owner = Member::query()->where('phone', $phone)->whereNull('disabled_at')->first();
        if ($owner === null) {
            return;
        }

        $platforms = Platform::query()->available()->where('name', $platformName)
            ->whereIn('id', DB::table('platform_registration_intents')->select('platform_id')
                ->where('member_id', $owner->id)->whereNull('revoked_at'))->limit(2)->get();
        if ($platforms->count() !== 1) {
            return;
        }
        $platform = $platforms->first();
        if ($platform->name !== $platformName || $platform->bindings()->whereBelongsTo($owner)->exists()) {
            return;
        }

        RateLimiter::attempt("platform-registration:{$owner->id}:{$platform->id}", 1, function () use ($owner, $platform, $phone): void {
            $attempt = DB::transaction(function () use ($owner, $platform): ?PlatformBindingAttempt {
                $intent = $this->activeIntent($owner, $platform)->lockForUpdate()->first();
                if ($intent === null) {
                    return null;
                }
                $attempt = $this->attempt($owner, $platform, $intent);
                if ($intent->platform_binding_attempt_id === null) {
                    $this->activeIntent($owner, $platform)->update(['platform_binding_attempt_id' => $attempt->id]);
                }
                if ($attempt->poll_until !== null
                    && ($attempt->status !== 'processing' || $attempt->registration_phone !== $owner->phone || $this->expireIfDue($attempt))) {
                    return null;
                }
                $attempt->update(['callback_at' => now()]);

                return $attempt;
            }, 3);
            if ($attempt !== null) {
                $this->check($attempt, $owner, $platform, $phone, fromPoll: false);
            }
        }, 10);
    }

    public function poll(int $attemptId): ?int
    {
        $attempt = PlatformBindingAttempt::query()->with(['member', 'platform'])->find($attemptId);
        if ($attempt === null || $attempt->method !== 'automatic' || $attempt->status !== 'processing'
            || $attempt->poll_until === null || $this->expireIfDue($attempt)) {
            return null;
        }

        $owner = $attempt->member;
        $platform = $attempt->platform;
        if ($owner === null || $platform === null || $owner->disabled_at !== null || $owner->phone !== $attempt->registration_phone
            || ! $this->activeIntent($owner, $platform)->where('platform_binding_attempt_id', $attempt->id)->exists()
            || $platform->bindings()->whereBelongsTo($owner)->exists()) {
            $attempt->fail('注册申请已变更或平台账号已绑定。');

            return null;
        }

        $interval = PollPlatformRegistration::INTERVAL_SECONDS;
        $startedAt = now()->timestamp;
        $firstCheckAt = $attempt->created_at->timestamp + $interval;
        if ($startedAt < $firstCheckAt) {
            return $firstCheckAt - $startedAt;
        }

        if ($platform->status() === 'available') {
            $this->check($attempt, $owner, $platform, $owner->phone, fromPoll: true);
        }

        $attempt->refresh();
        if ($attempt->status !== 'processing' || $this->expireIfDue($attempt)) {
            return null;
        }

        return max(1, min($startedAt + $interval, $attempt->poll_until->timestamp) - now()->timestamp);
    }

    private function check(PlatformBindingAttempt $attempt, Member $owner, Platform $platform, string $phone, bool $fromPoll): void
    {
        Cache::lock('platform-registration-lookup:'.$attempt->id, 20)->get(function () use ($attempt, $owner, $platform, $phone, $fromPoll): void {
            $attempt->refresh();
            if ($attempt->status === 'succeeded' || ($attempt->poll_until !== null
                && ($attempt->status !== 'processing' || $this->expireIfDue($attempt)))) {
                return;
            }
            try {
                $account = $platform->network->queryDriver()->lookup($platform->active_query, $phone);
                if ($account === null) {
                    $this->recordFailure($attempt, PlatformQueryFailure::label('not_found'));

                    return;
                }
                $registeredAt = $account->registeredAt;
                if ($attempt->poll_until !== null && ($registeredAt === null
                    ? $fromPoll
                    : $registeredAt->gt($account->observedAt)
                        || ($platform->network !== PlatformNetwork::Wg && $registeredAt->lt($attempt->created_at)))) {
                    $this->recordFailure($attempt, '尚未查到本次平台注册的账号。');

                    return;
                }
                $this->binding->complete($owner, $platform, $phone, $account, function (Member $current, Platform $currentPlatform) use ($phone, $platform, $attempt): void {
                    abort_if($current->phone !== $phone || $currentPlatform->name !== $platform->name, 409);
                    abort_if($attempt->poll_until?->lte(now()), 409, '5 分钟内未确认平台注册成功。');
                    abort_unless($this->activeIntent($current, $currentPlatform)->where('platform_binding_attempt_id', $attempt->id)->delete() === 1, 409);
                }, $attempt);
            } catch (PlatformQueryFailure $failure) {
                $this->recordFailure($attempt, PlatformQueryFailure::label($failure->kind));
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [401, 403, 404, 409], true)) {
                    throw $exception;
                }
                $this->recordFailure($attempt, $exception->getMessage() ?: '会员或平台状态已变更，绑定未完成。');
            }
        });
    }

    private function expireIfDue(PlatformBindingAttempt $attempt): bool
    {
        if (! $attempt->poll_until?->lte(now())) {
            return false;
        }
        PlatformBindingAttempt::query()->whereKey($attempt->id)->where('status', 'processing')->update([
            'status' => 'failed', 'failure_reason' => '5 分钟内未确认平台注册成功。',
        ]);

        return true;
    }

    private function recordFailure(PlatformBindingAttempt $attempt, string $reason): void
    {
        if ($attempt->poll_until === null) {
            $attempt->fail($reason);
        } elseif (! $this->expireIfDue($attempt)) {
            PlatformBindingAttempt::query()->whereKey($attempt->id)->where('status', 'processing')
                ->update(['failure_reason' => mb_substr($reason, 0, 300)]);
        }
    }

    private function activeIntent(Member $member, Platform $platform): Builder
    {
        return DB::table('platform_registration_intents')->where('member_id', $member->id)
            ->where('platform_id', $platform->id)->whereNull('revoked_at');
    }

    private function attempt(Member $owner, Platform $platform, ?object $intent = null): PlatformBindingAttempt
    {
        $intent ??= $this->activeIntent($owner, $platform)->first();
        $record = isset($intent->platform_binding_attempt_id) ? PlatformBindingAttempt::find($intent->platform_binding_attempt_id) : null;

        return $record ?? PlatformBindingAttempt::create([
            'member_id' => $owner->id, 'platform_id' => $platform->id,
            'method' => 'automatic', 'status' => 'processing',
        ]);
    }
}
