<?php

namespace App\Platforms;

use App\Jobs\RetryPlatformQuery;
use App\Models\Platform;
use App\Models\PlatformFundTask;
use App\Models\User;
use App\Points\PlatformRebateTiers;
use App\Points\PointRules;
use App\Storage\PublicImages;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class PlatformAdministration
{
    private const QUERY_RETRIES = 5;

    public const PERMISSIONS = [
        'platforms.view', 'platforms.edit', 'platforms.configure-query',
        'platforms.test-query', 'platforms.change-status',
    ];

    public function __construct(private readonly PublicImages $images) {}

    public function create(array $data, User $operator, #[SensitiveParameter] ?array $query = null): Platform
    {
        abort_unless($operator->hasPermission('platforms.edit'), 403);
        $profile = Validator::make($data + ['network' => PlatformNetwork::Panda->value], [
            'network' => ['required', 'string', Rule::enum(PlatformNetwork::class)],
        ])->validate();
        $network = PlatformNetwork::from($profile['network']);
        $draft = null;
        if ($query !== null) {
            abort_unless($operator->hasPermission('platforms.configure-query'), 403);
            $draft = $network->queryDriver()->validateConfiguration($query);
        }

        return $this->saveProfile(new Platform(['network' => $network]), $data + ['rating' => Platform::DEFAULT_RATING], $operator, $draft);
    }

    public function update(Platform $platform, array $data, User $operator): Platform
    {
        abort_unless($operator->hasPermission('platforms.edit'), 403);

        return $this->saveProfile($platform, $data, $operator);
    }

    public function saveQuery(Platform $platform, #[SensitiveParameter] array $data, User $operator): void
    {
        abort_unless($operator->hasPermission('platforms.configure-query'), 403);

        $configuration = $platform->network->queryDriver()->validateConfiguration($data);

        DB::transaction(function () use ($platform, $configuration, $operator): void {
            $current = Platform::query()->lockForUpdate()->findOrFail($platform->id);
            $current->forceFill([
                'draft_query' => $configuration,
                'query_revision' => $current->query_revision + 1,
            ])->save();
            $this->audit($current, $operator, 'query_configured', $current->query_revision);
        }, 3);
    }

    public function queryForm(Platform $platform, User $operator): array
    {
        abort_unless($operator->hasPermission('platforms.configure-query'), 403);
        return $platform->network->queryDriver()->formState($platform->draft_query ?? $platform->active_query);
    }

    public function testQuery(Platform $platform, User $operator, ?Closure $onResponse = null): string
    {
        abort_unless($operator->hasPermission('platforms.test-query'), 403);

        $snapshot = Platform::query()->findOrFail($platform->id);
        $isDraft = $snapshot->getRawOriginal('draft_query') !== null;
        $configuration = $isDraft ? $snapshot->draft_query : $snapshot->active_query;
        if ($configuration === null) {
            throw ValidationException::withMessages(['endpoint' => '请先保存平台查询接口。']);
        }

        try {
            $driver = $snapshot->network->queryDriver();
            $account = $driver->lookupTestAccount(
                $configuration,
                $operator->hasPermission('platforms.configure-query') ? $onResponse : null,
            );
            $result = $account === null ? 'not_found' : 'passed';

            if ($isDraft && $account !== null && isset($configuration['net_profit_field']) && $account->netProfit === null) {
                $result = 'net_profit_schema';
            }
        } catch (PlatformQueryFailure $failure) {
            $result = $failure->kind;
        }

        return DB::transaction(function () use ($snapshot, $isDraft, $configuration, $operator, $result): string {
            $current = Platform::query()->lockForUpdate()->findOrFail($snapshot->id);
            $revision = $isDraft ? $snapshot->query_revision : $snapshot->active_query_revision;
            if ($current->network !== $snapshot->network || $current->query_revision !== $snapshot->query_revision
                || $current->active_query_revision !== $snapshot->active_query_revision) {
                $this->audit($current, $operator, 'query_tested', $revision, 'stale');

                return 'stale';
            }

            $current->forceFill(['query_tested_at' => now(), 'last_query_result' => $result]);
            if ($isDraft && $result === 'passed') {
                $current->forceFill([
                    'active_query' => $configuration,
                    'active_query_revision' => $revision,
                    'draft_query' => null,
                ]);
            }

            if (! $isDraft || $result === 'passed') {
                $this->updateHealth($current, $result, recover: $result === 'passed');
            }
            $current->save();
            $this->audit($current, $operator, 'query_tested', $revision, $result);

            return $result;
        }, 3);
    }

    public function setDisabled(Platform $platform, bool $disabled, User $operator): void
    {
        abort_unless($operator->hasPermission('platforms.change-status'), 403);

        DB::transaction(function () use ($platform, $disabled, $operator): void {
            $current = Platform::query()->lockForUpdate()->findOrFail($platform->id);
            abort_if($current->archived_at !== null, 404);
            if ($current->manually_disabled === $disabled) {
                return;
            }

            $current->forceFill(['manually_disabled' => $disabled, 'query_retry_token' => null])->save();
            if ($disabled) {
                PlatformFundTask::pauseForPlatform($current->id);
            }
            $this->audit($current, $operator, $disabled ? 'disabled' : 'restored');
        }, 3);
    }

    public function archive(Platform $platform, User $operator): void
    {
        abort_unless($operator->hasPermission('platforms.delete'), 403);
        DB::transaction(function () use ($platform, $operator): void {
            $current = Platform::query()->lockForUpdate()->findOrFail($platform->id);
            if ($current->archived_at !== null) {
                return;
            }

            $current->forceFill([
                'archived_at' => now(), 'manually_disabled' => true, 'featured_position' => null, 'query_retry_token' => null,
            ])->save();
            PlatformFundTask::pauseForPlatform($current->id);
            $this->audit($current, $operator, 'deleted');
        }, 3);
    }

    public function recordQueryOutcome(Platform $snapshot, string $result): void
    {
        DB::transaction(function () use ($snapshot, $result): void {
            $current = Platform::query()->lockForUpdate()->findOrFail($snapshot->id);
            if ($current->network !== $snapshot->network || $current->active_query_revision !== $snapshot->active_query_revision || $current->status() !== 'available') {
                return;
            }

            $this->updateHealth($current, $result);
            $current->save();
        }, 3);
    }

    public function retryQueryHealth(int $platformId, string $token): bool
    {
        $snapshot = Platform::query()->available()->where('query_retry_token', $token)->find($platformId);
        if ($snapshot === null) {
            return false;
        }

        try {
            $account = $snapshot->network->queryDriver()->lookupTestAccount($snapshot->active_query);
            $result = $account === null ? 'not_found' : 'passed';
        } catch (PlatformQueryFailure $failure) {
            $result = $failure->kind;
        }

        return DB::transaction(function () use ($snapshot, $token, $result): bool {
            $current = Platform::query()->available()->where('query_retry_token', $token)->lockForUpdate()->find($snapshot->id);
            if ($current === null || $current->active_query_revision !== $snapshot->active_query_revision
                || $current->network !== $snapshot->network || $current->query_failures !== $snapshot->query_failures) {
                return false;
            }
            if ($this->isReachable($result)) {
                $this->updateHealth($current, $result);
                $current->save();

                return false;
            }

            $count = $current->query_failures + 1;
            $current->forceFill(['query_failures' => $count]);
            if ($count === 1 + self::QUERY_RETRIES) {
                $current->forceFill([
                    'query_unhealthy_at' => now(),
                    'query_health_reason' => $result,
                    'query_retry_token' => null,
                ]);
                PlatformFundTask::pauseForPlatform($current->id);
            }
            $current->save();

            return $current->query_retry_token !== null;
        }, 3);
    }

    public function cancelQueryRetry(int $platformId, string $token): void
    {
        Platform::query()->whereKey($platformId)->where('query_retry_token', $token)
            ->update(['query_retry_token' => null, 'query_failures' => 0]);
    }

    private function saveProfile(Platform $platform, array $data, User $operator, #[SensitiveParameter] ?array $draft = null): Platform
    {
        return $this->images->apply($data, 'logo_url', fn (array $profile) => $this->persistProfile($platform, $profile, $operator, $draft));
    }

    private function persistProfile(Platform $platform, array $data, User $operator, #[SensitiveParameter] ?array $draft): Platform
    {
        $position = Rule::unique('platforms', 'featured_position');
        if ($platform->exists) {
            $position->ignore($platform);
        }

        $requiresVirtualPair = true;
        if ($platform->hasPartialVirtualTier()) {
            $previousTier = $platform->virtualTierFormState();
            $submittedTier = array_replace(array_fill_keys(array_keys($previousTier), null), array_intersect_key($data, $previousTier));
            $requiresVirtualPair = array_map(fn (mixed $value): mixed => blank($value) ? null : $value, $submittedTier) !== $previousTier;
        }

        $profile = Validator::make($data, [
            'name' => 'required|string|max:120',
            'promotion_url' => 'required|string|max:2048|url:https',
            'logo_url' => PublicImages::urlRules(),
            'description' => 'nullable|string|max:2000',
            'minimum_deposit_brl' => 'nullable|numeric|between:0,9999999999.99|decimal:0,2',
            'minimum_withdrawal_brl' => 'nullable|numeric|between:0,9999999999.99|decimal:0,2',
            'withdrawal_time' => 'nullable|string|max:120',
            'support_url' => 'nullable|string|max:2048|url:https',
            'rating' => 'required|numeric|between:1,5|decimal:0,1',
            'guarantee_amount_brl' => 'nullable|numeric|between:0,9999999999.99|decimal:0,2',
            'max_rebate_percent' => 'nullable|numeric|between:0,100|decimal:0,6',
            'virtual_max_wager_multiplier' => [
                ...PlatformRebateTiers::VIRTUAL_MULTIPLIER_RULES, ...($requiresVirtualPair ? ['required_with:virtual_max_rebate_percent'] : []),
            ],
            'virtual_max_rebate_percent' => [
                ...PlatformRebateTiers::VIRTUAL_PERCENT_RULES, ...($requiresVirtualPair ? ['required_with:virtual_max_wager_multiplier'] : []),
            ],
            'featured_position' => ['nullable', 'integer', 'between:1,10', $position],
        ], ['featured_position.unique' => '该精选位置已被占用。'])->validate();

        foreach (['virtual_max_wager_multiplier', 'virtual_max_rebate_percent'] as $field) {
            if (array_key_exists($field, $profile)) {
                $profile[$field.'_micros'] = filled($profile[$field]) ? PointRules::toUnits((string) $profile[$field]) : null;
                unset($profile[$field]);
            }
        }

        try {
            return DB::transaction(function () use ($platform, $operator, $profile, $draft): Platform {
                $action = $platform->exists ? 'profile_updated' : 'created';
                $platform->fill($profile);
                if ($draft !== null) {
                    $platform->forceFill(['draft_query' => $draft, 'query_revision' => 1]);
                }
                $platform->save();
                $this->audit($platform, $operator, $action);
                if ($draft !== null) {
                    $this->audit($platform, $operator, 'query_configured', $platform->query_revision);
                }

                return $platform->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['featured_position' => '该精选位置已被占用。']);
        }
    }

    private function updateHealth(Platform $platform, string $result, bool $recover = false): void
    {
        if ($this->isReachable($result)) {
            $platform->forceFill(['query_failures' => 0, 'query_retry_token' => null]);
            if ($recover) {
                $platform->forceFill(['query_unhealthy_at' => null, 'query_health_reason' => null]);
            }

            return;
        }

        if ($platform->status() === 'available' && $platform->query_retry_token === null) {
            $platformId = $platform->id;
            $token = (string) Str::uuid();
            $platform->forceFill(['query_failures' => 1, 'query_retry_token' => $token]);
            DB::afterCommit(fn () => RetryPlatformQuery::dispatch($platformId, $token));
        }
    }

    private function isReachable(string $result): bool
    {
        return in_array($result, ['passed', 'not_found', 'ambiguous'], true);
    }

    private function audit(Platform $platform, User $operator, string $action, ?int $revision = null, ?string $result = null): void
    {
        DB::table('platform_audits')->insert([
            'platform_id' => $platform->id, 'user_id' => $operator->id, 'action' => $action,
            'query_revision' => $revision, 'result' => $result, 'created_at' => now(),
        ]);
    }
}
