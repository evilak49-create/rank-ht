<?php

namespace App\Points;

use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Platforms\PlatformAccount;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\WgPlatformQuery;
use Carbon\CarbonImmutable;

class RegistrationBaseline
{
    public function forBinding(PlatformBinding $binding, Platform $platform, PlatformAccount $account, bool $rescue = false): ?array
    {
        $registeredAt = $binding->member?->created_at?->toImmutable();
        $providerRegisteredAt = $account->registeredAt;
        if ($registeredAt === null || $providerRegisteredAt === null || $providerRegisteredAt->gt($account->observedAt)) {
            return null;
        }

        $baseline = [
            'deposit_cents' => 0, 'valid_bet_cents' => 0, 'net_profit_cents' => 0,
            'observed_at' => $registeredAt->toISOString(),
        ];
        if ($providerRegisteredAt->gte($registeredAt)) {
            return $baseline;
        }

        $driver = $platform->network->queryDriver();
        if (! $driver instanceof WgPlatformQuery) {
            $noPriorActivity = $binding->baseline_version === 1 && $binding->baseline_deposit_cents === 0
                && $binding->baseline_valid_bet_cents === 0;

            $rescueSnapshot = $binding->rescue_baseline;
            $noPriorLoss = ($rescueSnapshot['net_profit_cents'] ?? null) === 0
                && ($rescueSnapshot['observed_at'] ?? null) === $binding->baseline_observed_at->toISOString()
                && ($rescueSnapshot['source'] ?? null) === $account->netProfit?->source;

            if ($noPriorActivity && (! $rescue || $noPriorLoss)) {
                return $baseline;
            }

            throw new PlatformQueryFailure('registration_history');
        }
        if ($rescue && isset($platform->active_query['net_profit_field'])) {
            throw new PlatformQueryFailure('registration_history');
        }

        if (! $rescue && $providerRegisteredAt->lt($account->observedAt->copy()->subDays(30))) {
            $reconstructed = $this->cashbackFromRecentBinding($binding, $platform, $driver, $account, $registeredAt);
            if ($reconstructed !== null) {
                return $reconstructed + $baseline;
            }
        }

        $prior = $driver->totalsAtBinding($platform->active_query, $account, $registeredAt);
        $deposit = $driver->depositBefore($platform->active_query, $account, $registeredAt);
        if ($prior['valid_bet_cents'] < 0 || $prior['valid_bet_cents'] > $account->validBetCents) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        return $prior + ['deposit_cents' => $deposit] + $baseline;
    }

    private function cashbackFromRecentBinding(
        PlatformBinding $binding, Platform $platform, WgPlatformQuery $driver, PlatformAccount $account, CarbonImmutable $registeredAt,
    ): ?array {
        $boundAt = $binding->baseline_observed_at->toImmutable();
        $config = $platform->active_query;
        $source = hash('sha256', json_encode([
            $config['endpoint'], $config['site_code'], $account->id, $registeredAt->toISOString(), $boundAt->toISOString(),
            $binding->baseline_deposit_cents, $binding->baseline_valid_bet_cents,
        ], JSON_THROW_ON_ERROR));
        $existing = $binding->cashback_registration_baseline;
        if (($existing['source'] ?? null) === $source) {
            return $existing;
        }
        if ($registeredAt->gt($boundAt) || $boundAt->gt($account->observedAt)
            || $registeredAt->lt($account->observedAt->copy()->subDays(29))) {
            return null;
        }

        // Subtract the verified registration-to-binding records from the original binding snapshot.
        $deposit = $driver->recentDepositTotal($config, $account, $registeredAt, $boundAt);
        $bets = $driver->settledTotals($config, $account, $registeredAt, $boundAt->addMillisecond());
        $value = [
            'source' => $source,
            'deposit_cents' => $binding->baseline_deposit_cents - $deposit,
            'valid_bet_cents' => $binding->baseline_valid_bet_cents - $bets['valid_bet_cents'],
        ];
        if ($bets['valid_bet_cents'] < 0 || $value['deposit_cents'] < 0 || $value['valid_bet_cents'] < 0) {
            throw new PlatformQueryFailure('registration_history');
        }
        PlatformBinding::query()->whereKey($binding->id)->where('baseline_version', 1)
            ->update(['cashback_registration_baseline' => json_encode($value, JSON_THROW_ON_ERROR)]);

        return $value;
    }
}
