<?php

namespace App\Points;

use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\PointQuote;
use App\Platforms\PlatformAccount;
use App\Platforms\PlatformNetwork;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\WgPlatformQuery;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;

class CashbackLoss
{
    public function capture(PlatformBinding $binding, Platform $platform, PlatformAccount $account, array $snapshot, ?array $rescue = null): array
    {
        $from = CarbonImmutable::parse($snapshot['baseline_observed_at']);
        $until = $account->observedAt->toImmutable();
        $end = $account->rescueSnapshot() ?? $rescue['end'] ?? null;
        $loss = null;

        if ($end !== null) {
            $start = $this->startingProfit($binding, $account, $from, $end['source'], $snapshot, $rescue);
            if ($start !== null) {
                $loss = BigInteger::of($start)->minus($end['net_profit_cents']);
            }
        }
        if ($loss === null && $platform->network === PlatformNetwork::Wg) {
            try {
                $profit = app(WgPlatformQuery::class)->settledTotals($platform->active_query, $account, $from, $until);
                $loss = BigInteger::of($profit['net_profit_cents'])->negated();
            } catch (PlatformQueryFailure) {
                // A missing loss report does not invalidate a cashback payment.
            }
        }

        return [
            'net_loss_cents' => $loss === null ? null : (string) BigInteger::max(0, $loss),
            'cashback_profit' => $end === null ? null : ['source' => $end['source'], 'cents' => $end['net_profit_cents']],
        ];
    }

    private function startingProfit(PlatformBinding $binding, PlatformAccount $account, CarbonImmutable $from, string $source, array $snapshot, ?array $rescue): ?int
    {
        foreach ([$rescue['start'] ?? null, $binding->rescue_baseline] as $start) {
            if (($start['source'] ?? null) === $source && isset($start['net_profit_cents'], $start['observed_at'])
                && $from->timestamp === CarbonImmutable::parse($start['observed_at'])->timestamp
                && $start['deposit_cents'] === $account->depositCents - $snapshot['deposit_cents']
                && $start['valid_bet_cents'] === $account->validBetCents - $snapshot['valid_bet_cents']) {
                return (int) $start['net_profit_cents'];
            }
        }

        if ($account->registeredAt?->gte($from)) {
            return 0;
        }
        if ($binding->baseline_version <= 1) {
            return null;
        }

        $last = PointQuote::query()->where('platform_binding_id', $binding->id)
            ->where('baseline_version', $binding->baseline_version - 1)->whereNotNull('confirmed_at')->latest('id')->first();
        $previous = $last?->snapshot;
        $profit = $previous['cashback_profit'] ?? null;

        return ($profit['source'] ?? null) === $source && isset($profit['cents'], $previous['observed_at'])
            && $from->timestamp === CarbonImmutable::parse($previous['observed_at'])->timestamp ? (int) $profit['cents'] : null;
    }
}
