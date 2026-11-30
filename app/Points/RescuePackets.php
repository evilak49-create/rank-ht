<?php

namespace App\Points;

use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\PointQuote;
use App\Models\RescuePacket;
use App\Platforms\PlatformAccount;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\WgPlatformQuery;
use Brick\Math\BigInteger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RescuePackets
{
    private const SCALE = 100 * PointRules::SCALE;

    public function __construct(private readonly CashBalance $cash, private readonly RescueFund $legacy) {}

    public function capture(PlatformBinding $binding, Platform $platform, PlatformAccount $account): ?array
    {
        if (! DB::table('rescue_fund_settings')->where('id', 1)->value('packet_enabled')) {
            return null;
        }
        $driver = $platform->network->queryDriver();
        if ($driver instanceof WgPlatformQuery && $account->netProfit === null) {
            try {
                $account = $driver->withRescueProfit($platform->active_query, $account);
            } catch (PlatformQueryFailure) {
                return null;
            }
        }
        $end = $account->rescueSnapshot();
        if ($end === null) {
            return null;
        }

        $original = $binding->rescue_baseline;
        $start = $original;
        if (! RescuePacket::query()->where('platform_binding_id', $binding->id)->whereNull('calculation->manual_batch')->exists()) {
            try {
                $start = $this->legacy->prepareRegistrationBaseline($binding, $platform, $account, persist: false)->rescue_baseline;
            } catch (PlatformQueryFailure) {
                // An existing verified snapshot can still be compared with the current one.
            }
        }

        return compact('original', 'start', 'end');
    }

    public function generate(PlatformBinding $binding, Platform $platform, PointQuote $quote, ?array $snapshots): void
    {
        if ($snapshots === null || $quote->dispatch_day === null || $quote->confirmed_at === null || $quote->rebate_cents <= 0) {
            return;
        }
        $settings = DB::table('rescue_fund_settings')->where('id', 1)->first();
        if (! $settings?->packet_enabled) {
            return;
        }
        $issued = RescuePacket::query()->where('member_id', $binding->member_id)->where('platform_id', $platform->id);
        if ((clone $issued)->where('business_day', $quote->dispatch_day)->exists()) {
            return;
        }
        $last = $issued->where('platform_binding_id', $binding->id)->whereNull('calculation->manual_batch')->latest('id')->first();
        $end = $snapshots['end'];
        $initial = $binding->rescue_baseline === $snapshots['original'] ? $snapshots['start'] : $binding->rescue_baseline;
        $start = $last?->calculation['end'] ?? $initial;
        if ($start === null) {
            $binding->forceFill(['rescue_baseline' => $end])->save();

            return;
        }
        if ($start['source'] !== $end['source'] || $start['observed_at'] >= $end['observed_at']) {
            return;
        }
        if ($last === null && $start !== $binding->rescue_baseline) {
            $binding->forceFill(['rescue_baseline' => $start])->save();
        }
        $deposit = $end['deposit_cents'] - $start['deposit_cents'];
        $loss = BigInteger::of($start['net_profit_cents'])->minus($end['net_profit_cents']);
        $lossPercent = (int) $settings->loss_percent_micros;
        if ($deposit <= 0 || $loss->multipliedBy(self::SCALE)->isLessThan(BigInteger::of($deposit)->multipliedBy($lossPercent))) {
            return;
        }

        $triggerDeposit = (int) $quote->snapshot['deposit_cents'];
        $actual = PointRules::toUnits($quote->snapshot['rebate_percent']);
        $maximum = PointRules::toUnits($quote->snapshot['max_rebate_percent'] ?? '0');
        $amount = BigInteger::of($triggerDeposit)->multipliedBy($maximum - $actual)->quotient(self::SCALE);
        if ($amount->isLessThan(1) || $amount->isGreaterThan(CashBalance::MAX_CENTS)) {
            return;
        }

        $release = RescuePacket::query()->where('member_id', $binding->member_id)->where('business_day', $quote->dispatch_day)
            ->where('release_at', '>', now())->max('release_at');
        RescuePacket::create([
            'member_id' => $binding->member_id, 'platform_id' => $platform->id, 'platform_binding_id' => $binding->id,
            'platform_name' => $platform->name, 'point_quote_id' => $quote->id, 'business_day' => $quote->dispatch_day,
            'amount_cents' => $amount->toInt(), 'release_at' => $release,
            'calculation' => [
                'start' => $start, 'end' => $end, 'deposit_cents' => $deposit, 'net_loss_cents' => (string) $loss,
                'loss_percent_micros' => $lossPercent, 'trigger_deposit_cents' => $triggerDeposit,
                'actual_percent_micros' => $actual, 'maximum_percent_micros' => $maximum,
                'rebate_cents' => $quote->rebate_cents, 'rule_id' => $quote->point_rule_id,
            ],
        ]);
        $binding->forceFill(['rescue_baseline' => $end])->save();
    }

    public function schedule(): void
    {
        $groups = RescuePacket::query()->whereNull('release_at')->distinct()->get(['member_id', 'business_day']);
        foreach ($groups as $group) {
            DB::transaction(function () use ($group): void {
                $member = Member::query()->lockForUpdate()->find($group->member_id);
                if ($member === null || $member->disabled_at !== null) {
                    return;
                }
                $day = $group->business_day;
                $packets = RescuePacket::query()->where('member_id', $member->id)->where('business_day', $day);
                $scheduled = (clone $packets)->whereNotNull('release_at')->latest('release_at')->first();
                $now = now();
                if ($scheduled?->release_at?->isFuture()) {
                    $release = $scheduled->release_at;
                } else {
                    $noon = Carbon::parse($day, CashbackSchedule::TIMEZONE)->setTime(12, 0)->utc();
                    $quotes = PointQuote::query()->where('member_id', $member->id)->where('dispatch_day', $day);
                    $first = (clone $quotes)->where('rebate_cents', '>', 0)->min('confirmed_at');
                    $last = $quotes->max('created_at');
                    $deadline = $first === null ? $now : Carbon::parse($first)->addMinutes(15);
                    $incomplete = $scheduled === null && PlatformBinding::query()->where('member_id', $member->id)
                        ->where('created_at', '<=', $noon)
                        ->whereHas('platform', fn ($query) => $query->where('manually_disabled', false)
                            ->whereNotNull('active_query_revision')->where(fn ($health) => $health
                            ->whereNull('query_unhealthy_at')->orWhere('query_unhealthy_at', '>=', $noon)))
                        ->whereDoesntHave('pointQuotes', fn ($query) => $query->where('dispatch_day', $day))->exists();
                    if ($incomplete && $deadline->gt($now)) {
                        return;
                    }
                    $completed = $last === null ? $now : Carbon::parse($last);
                    $anchor = match (true) {
                        $scheduled !== null => $now,
                        $incomplete => $deadline,
                        default => $completed,
                    };
                    $release = $anchor->copy()->addMinutes(random_int(1, 30));
                }
                $packets->whereNull('release_at')->update(['release_at' => $release]);
            }, 3);
        }
    }

    public function markRainSeen(Member $member, int $id): bool
    {
        return DB::transaction(function () use ($member, $id): bool {
            $owner = Member::query()->lockForUpdate()->findOrFail($member->id);
            abort_if($owner->disabled_at !== null || $owner->session_version !== $member->session_version, 403);
            $packet = RescuePacket::query()->where('member_id', $owner->id)->findOrFail($id);
            abort_if($packet->release_at === null || $packet->release_at->isFuture(), 404);
            $batch = RescuePacket::query()->where('member_id', $owner->id)
                ->where('business_day', $packet->business_day)->where('release_at', $packet->release_at);
            if ((clone $batch)->whereNotNull('rain_seen_at')->exists() || ! (clone $batch)->whereNull('opened_at')->exists()) {
                return false;
            }

            $batch->update(['rain_seen_at' => now()]);

            return true;
        }, 3);
    }

    public function open(Member $member, int $id): RescuePacket
    {
        return DB::transaction(function () use ($member, $id): RescuePacket {
            $owner = Member::query()->lockForUpdate()->findOrFail($member->id);
            abort_if($owner->disabled_at !== null || $owner->session_version !== $member->session_version, 403);
            $packet = RescuePacket::query()->where('member_id', $owner->id)->lockForUpdate()->findOrFail($id);
            abort_if($packet->release_at === null || $packet->release_at->isFuture(), 404);
            if ($packet->opened_at === null) {
                $this->cash->refund($owner, $packet->amount_cents, 'rescue_packet', $packet->id);
                $packet->update(['opened_at' => now()]);
            }

            return $packet;
        }, 3);
    }
}
