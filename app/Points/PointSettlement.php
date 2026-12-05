<?php

namespace App\Points;

use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\PointQuote;
use App\Models\PointRule;
use App\Platforms\PlatformAccount;
use App\Platforms\PlatformAdministration;
use App\Platforms\PlatformNetwork;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\WgPlatformQuery;
use App\Promotion\PromotionTracking;
use Brick\Math\BigInteger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PointSettlement
{
    private const SETTLEMENT_SCALE = 100_000_000;

    public function __construct(
        private readonly PlatformAdministration $platforms,
        private readonly CashBalance $cash,
        private readonly RegistrationBaseline $registrationBaseline,
        private readonly RescuePackets $rescuePackets,
        private readonly CashbackLoss $cashbackLoss,
    ) {}

    public function totals(Member $member, string $bindingId): array
    {
        $binding = PlatformBinding::query()->where('member_id', $member->id)->findOrFail($bindingId);
        $platform = Platform::query()->available()->findOrFail($binding->platform_id);
        $account = $this->lookupBoundAccount($binding, $platform);

        return [
            'total_deposit_cents' => (string) $account->depositCents,
            'total_valid_bet_cents' => (string) $account->validBetCents,
        ];
    }

    public function preview(PlatformBinding $binding): array
    {
        $rule = PointRule::query()->latest('id')->firstOrFail();
        $platform = Platform::query()->available()->findOrFail($binding->platform_id);
        $key = implode(':', [
            'cashback-preview:platform', $binding->id, $binding->baseline_version, $rule->id,
            $platform->virtual_max_wager_multiplier_micros, $platform->virtual_max_rebate_percent_micros,
        ]);

        return Cache::remember($key, 120, function () use ($binding, $rule, $platform): array {
            $account = $this->lookupBoundAccount($binding, $platform);
            try {
                $baseline = $this->initialBaseline($binding, $platform, $account);
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 503 || $platform->network !== PlatformNetwork::Wg) {
                    throw $exception;
                }

                return [
                    'eligibility' => 'history_unavailable',
                    'current_cents' => null,
                    'estimated_cents' => null,
                    'observed_at' => $account->observedAt->toISOString(),
                    'observed_deposit_cents' => $account->depositCents,
                    'observed_valid_bet_cents' => $account->validBetCents,
                ];
            }
            $values = $this->quoteValues($binding, $platform, $account, pauseOnRegression: false, rule: $rule, baseline: $baseline);

            return [
                'current_cents' => $values['rebate_cents'],
                'estimated_cents' => $values['snapshot']['estimated_rebate_cents'],
                'eligibility' => $values['eligibility'],
                ...$values['snapshot'],
            ];
        });
    }

    public function dispatchDaily(int $bindingId, string $day): void
    {
        $noon = CashbackSchedule::noon();
        if ($noon->toDateString() !== $day || $noon->isFuture() ||
            PointQuote::query()->where('platform_binding_id', $bindingId)->where('dispatch_day', $day)->exists()) {
            return;
        }

        $binding = PlatformBinding::query()->with('member')->find($bindingId);
        $platform = $binding ? Platform::query()->available()->find($binding->platform_id) : null;
        if (! $platform || ! $binding->member || $binding->member->disabled_at !== null || $binding->created_at->gt($noon)) {
            return;
        }
        $account = $this->lookupBoundAccount($binding, $platform);
        $baseline = $this->initialBaseline($binding, $platform, $account);
        $rule = PointRule::query()->latest('id')->firstOrFail();
        $preview = $this->quoteValues($binding, $platform, $account, pauseOnRegression: false, rule: $rule, baseline: $baseline);
        $rescue = $preview['rebate_cents'] > 0 ? $this->rescuePackets->capture($binding, $platform, $account) : null;
        $loss = $preview['rebate_cents'] > 0
            ? $this->cashbackLoss->capture($binding, $platform, $account, $preview['snapshot'], $rescue) : [];

        DB::transaction(function () use ($binding, $platform, $account, $day, $baseline, $rule, $rescue, $loss): void {
            $platform = $this->lockPlatform($platform);
            $owner = Member::query()->lockForUpdate()->findOrFail($binding->member_id);
            $current = PlatformBinding::query()->lockForUpdate()->findOrFail($binding->id);
            if ($owner->disabled_at !== null ||
                PointQuote::query()->where('platform_binding_id', $current->id)->where('dispatch_day', $day)->exists()) {
                return;
            }
            abort_unless($current->baseline_version === $binding->baseline_version, 409, 'Cashback baseline changed during dispatch.');

            $values = $this->quoteValues($current, $platform, $account, rule: $rule, baseline: $baseline);
            $values['snapshot'] += $loss;
            $quote = PointQuote::create([
                'member_id' => $owner->id, 'platform_id' => $platform->id, 'platform_binding_id' => $current->id,
                'baseline_version' => $current->baseline_version, 'dispatch_day' => $day,
                ...$values,
                'expires_at' => now(),
            ]);

            if ($quote->eligibility === 'eligible') {
                $this->postCashback($owner, $current, $quote);
                $this->rescuePackets->generate($current, $platform, $quote, $rescue);
            }
        }, 3);
    }

    public function quote(Member $member, string $bindingId): PointQuote
    {
        $binding = PlatformBinding::query()->where('member_id', $member->id)->findOrFail($bindingId);
        $platform = Platform::query()->available()->findOrFail($binding->platform_id);
        $account = $this->lookupBoundAccount($binding, $platform);
        $baseline = $this->initialBaseline($binding, $platform, $account);

        return DB::transaction(function () use ($member, $binding, $platform, $account, $baseline): PointQuote {
            $platform = $this->lockPlatform($platform);
            $this->lockMember($member);
            $current = PlatformBinding::query()->lockForUpdate()->findOrFail($binding->id);
            abort_unless($current->baseline_version === $binding->baseline_version, 409, '结算基线已变更，请重新查询。');

            return PointQuote::create([
                'member_id' => $member->id, 'platform_id' => $platform->id, 'platform_binding_id' => $binding->id,
                'baseline_version' => $current->baseline_version,
                ...$this->quoteValues($current, $platform, $account, baseline: $baseline),
                'expires_at' => now()->addMinutes(10),
            ]);
        }, 3);
    }

    public function confirm(Member $member, string $quoteId): PointQuote
    {
        $quote = PointQuote::query()->where('member_id', $member->id)->findOrFail($quoteId);
        if ($quote->confirmed_at !== null) {
            return $quote;
        }
        abort_unless($quote->status() === 'pending', 409, '报价已过期，请重新查询。');
        $binding = PlatformBinding::query()->findOrFail($quote->platform_binding_id);
        if ($binding->baseline_version !== $quote->baseline_version) {
            $quote->refresh();
            abort_unless($quote->confirmed_at !== null, 409, '结算基线已更新，请重新查询。');

            return $quote;
        }
        abort_if($binding->settlement_paused_at !== null, 409, '该报价暂不可兑换。');
        $platform = Platform::query()->available()->findOrFail($quote->platform_id);
        $account = $this->lookupBoundAccount($binding, $platform);
        $baseline = $this->initialBaseline($binding, $platform, $account);

        $preview = $this->quoteValues($binding, $platform, $account, pauseOnRegression: false, baseline: $baseline);
        $loss = $preview['rebate_cents'] > 0
            ? $this->cashbackLoss->capture($binding, $platform, $account, $preview['snapshot']) : [];
        $result = DB::transaction(function () use ($member, $quote, $platform, $account, $baseline, $loss): PointQuote {
            $platform = $this->lockPlatform($platform);
            $owner = $this->lockMember($member);
            $binding = PlatformBinding::query()->lockForUpdate()->findOrFail($quote->platform_binding_id);
            $current = PointQuote::query()->lockForUpdate()->findOrFail($quote->id);
            if ($current->confirmed_at !== null) {
                return $current;
            }

            abort_unless($current->status() === 'pending', 409, '报价已过期，请重新查询。');
            abort_unless($binding->baseline_version === $current->baseline_version, 409, '结算基线已更新，请重新查询。');

            $values = $this->quoteValues($binding, $platform, $account, baseline: $baseline);
            $values['snapshot'] += $loss;
            $current->fill($values);
            if ($current->eligibility !== 'eligible') {
                $current->save();

                return $current;
            }

            $this->postCashback($owner, $binding, $current);

            return $current;
        }, 3);

        abort_if($result->confirmed_at === null, 409, $result->eligibility === 'insufficient_wager'
            ? '当前打码未达到返利标准'
            : '该报价暂不可兑换。');

        return $result;
    }

    private function postCashback(Member $owner, PlatformBinding $binding, PointQuote $quote): void
    {
        $this->cash->creditRebate($owner, $quote->rebate_cents, $quote->id);
        $snapshot = $quote->snapshot;
        $binding->forceFill([
            'baseline_deposit_cents' => $snapshot['observed_deposit_cents'],
            'baseline_valid_bet_cents' => $snapshot['observed_valid_bet_cents'],
            'baseline_observed_at' => $snapshot['observed_at'],
            'baseline_version' => $binding->baseline_version + 1,
        ])->save();

        $quote->forceFill(['confirmed_at' => now()])->save();
        app(PromotionTracking::class)->rebated($owner, $quote);
    }

    private function lockPlatform(Platform $platform): Platform
    {
        $current = Platform::query()->lockForUpdate()->findOrFail($platform->id);
        abort_unless($current->status() === 'available', 404);
        abort_unless($current->network === $platform->network && $current->active_query_revision === $platform->active_query_revision, 409, '平台配置已变更，请重新查询。');

        return $current;
    }

    private function lookupBoundAccount(PlatformBinding $binding, Platform $platform): PlatformAccount
    {
        try {
            $driver = $platform->network->queryDriver();
            $account = $driver instanceof WgPlatformQuery
                ? $driver->lookupAccount($platform->active_query, $binding->accountName(), $binding->query_phone, $binding->platform_account_id)
                : $driver->lookup($platform->active_query, $binding->query_phone);
        } catch (PlatformQueryFailure $failure) {
            $this->platforms->recordQueryOutcome($platform, $failure->kind);
            abort($failure->kind === 'ambiguous' ? 409 : 503, $failure->getMessage());
        }

        $this->platforms->recordQueryOutcome($platform, $account === null ? 'not_found' : 'passed');
        abort_if($account === null || $account->id !== $binding->platform_account_id, 409, '未能核对已绑定的合作方账号。');

        return $account;
    }

    private function lockMember(Member $member): Member
    {
        $owner = Member::query()->lockForUpdate()->findOrFail($member->id);
        abort_if($owner->disabled_at !== null, 403, '会员账号已禁用。');
        abort_if($owner->session_version !== $member->session_version, 401, '会员登录会话已失效。');

        return $owner;
    }

    private function initialBaseline(PlatformBinding $binding, Platform $platform, PlatformAccount $account): ?array
    {
        if ($binding->baseline_version !== 1) {
            return null;
        }

        try {
            return $this->registrationBaseline->forBinding($binding, $platform, $account);
        } catch (PlatformQueryFailure) {
            abort(503, '暂时无法核对平台在会员注册前的历史数据。');
        }
    }

    private function quoteValues(PlatformBinding $binding, Platform $platform, PlatformAccount $account, bool $pauseOnRegression = true, ?PointRule $rule = null, ?array $baseline = null): array
    {
        $rule ??= PointRule::query()->latest('id')->firstOrFail();
        $tiers = PlatformRebateTiers::effective($rule);
        $deposit = $account->depositCents - ($baseline['deposit_cents'] ?? $binding->baseline_deposit_cents);
        $bet = $account->validBetCents - ($baseline['valid_bet_cents'] ?? $binding->baseline_valid_bet_cents);
        $baselineAt = $baseline['observed_at'] ?? $binding->baseline_observed_at->toISOString();
        $depositBase = BigInteger::of(max(0, $deposit));
        $minimumMultiplier = $tiers[0]['multiplier_micros'] ?? null;
        $required = $this->wagerRequired($depositBase, $minimumMultiplier ?? 0);
        $matched = PlatformRebateTiers::matchWager($tiers, $deposit, $bet);
        $percent = $matched['percent_micros'] ?? 0;
        $estimate = PlatformRebateTiers::estimate(
            $tiers, $platform->virtual_max_wager_multiplier_micros, $platform->virtual_max_rebate_percent_micros,
        );
        $rebate = $depositBase->multipliedBy($percent)->quotient(self::SETTLEMENT_SCALE);

        $eligibility = match (true) {
            $binding->settlement_paused_at !== null => 'paused',
            $account->observedAt->toISOString() < $baselineAt => 'stale_snapshot',
            $deposit < 0 || $bet < 0 => 'regressed',
            $deposit === 0 => 'no_deposit',
            $tiers === [] => 'rebate_disabled',
            $matched === null => 'insufficient_wager',
            $rebate->isZero() => 'insufficient_rebate',
            $rebate->isGreaterThan(CashBalance::MAX_CENTS) => 'out_of_range',
            default => 'eligible',
        };
        if ($pauseOnRegression && $eligibility === 'regressed') {
            $binding->forceFill(['settlement_paused_at' => now()])->save();
        }

        return [
            'point_rule_id' => $rule->id,
            'eligibility' => $eligibility,
            'estimated_points' => 0,
            'rebate_cents' => $eligibility === 'eligible' ? $rebate->toInt() : 0,
            'snapshot' => [
                'baseline_observed_at' => $baselineAt,
                'observed_at' => $account->observedAt->toISOString(),
                'observed_deposit_cents' => $account->depositCents,
                'observed_valid_bet_cents' => $account->validBetCents,
                'deposit_cents' => $deposit, 'valid_bet_cents' => $bet,
                'required_bet_cents' => $this->amount($required),
                'point_required_bet_cents' => 0,
                'rebate_required_bet_cents' => $minimumMultiplier === null ? null : $this->amount($required),
                'points_per_brl' => PointRules::display(0),
                'wager_multiplier' => PointRules::display(0),
                'cash_only' => true,
                'rebate_enabled' => $tiers !== [],
                'estimated_rebate_cents' => $this->amount($depositBase
                    ->multipliedBy($estimate['percent_micros'])
                    ->quotient(self::SETTLEMENT_SCALE)),
                'estimated_wager_multiplier' => $estimate['multiplier_micros'] === null ? null : PointRules::display($estimate['multiplier_micros']),
                'estimated_rebate_percent' => PointRules::display($estimate['percent_micros']),
                'rebate_percent' => PointRules::display($percent),
                'rebate_wager_multiplier' => $minimumMultiplier === null ? null : PointRules::display($minimumMultiplier),
                'matched_rebate_wager_multiplier' => $matched === null ? null : PointRules::display($matched['multiplier_micros']),
                ...PlatformRebateTiers::summary($tiers),
                'remainder_before' => PointRules::display($binding->point_remainder, 8),
                'remainder_after' => PointRules::display($binding->point_remainder, 8),
            ],
        ];
    }

    private function wagerRequired(BigInteger $deposit, int $multiplier): BigInteger
    {
        return $deposit->multipliedBy($multiplier)->plus(PointRules::SCALE - 1)->quotient(PointRules::SCALE);
    }

    private function amount(BigInteger $value): int|string
    {
        return $value->isGreaterThan(PHP_INT_MAX) ? (string) $value : $value->toInt();
    }
}
