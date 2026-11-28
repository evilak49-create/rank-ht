<?php

namespace App\Points;

use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Platforms\PlatformAccount;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\WgPlatformQuery;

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

        $prior = $driver->totalsAtBinding($platform->active_query, $account, $registeredAt);
        $deposit = $driver->depositBefore($platform->active_query, $account, $registeredAt);
        if ($prior['valid_bet_cents'] < 0 || $prior['valid_bet_cents'] > $account->validBetCents) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        return $prior + ['deposit_cents' => $deposit] + $baseline;
    }
}
