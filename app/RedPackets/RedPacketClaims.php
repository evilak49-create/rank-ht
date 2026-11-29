<?php

namespace App\RedPackets;

use App\Activities\BusinessClock;
use App\Models\Member;
use App\Models\RedPacketRound;
use App\Models\RedPacketRule;
use Illuminate\Support\Facades\DB;

class RedPacketClaims
{
    public function __construct(
        private readonly RedPackets $packets,
        private readonly InvitationRewards $invitations,
        private readonly RedPacketLedger $ledger,
        private readonly BusinessClock $clock,
    ) {}

    public function status(Member $member): array
    {
        $day = $this->businessDate();
        $daily = DB::table('red_packet_claims')->where(['member_id' => $member->id, 'business_date' => $day])->first();

        return [
            'daily' => ['business_date' => $day, 'reward_cents' => $daily === null ? null : (int) $daily->reward_cents],
            'pending_invites' => $this->invitations->pending($member, RedPacketRule::query()->latest('id')->firstOrFail())->count(),
        ];
    }

    public function open(Member $member, string $kind, string $requestId): array
    {
        return DB::transaction(function () use ($member, $kind, $requestId): array {
            $owner = $this->packets->lockActive($member);
            $key = ['member_id' => $owner->id, 'kind' => $kind, 'request_id' => strtolower($requestId)];
            $existing = DB::table('red_packet_claims')->where($key)->first();
            if ($existing !== null) {
                return [RedPacketRound::findOrFail($existing->red_packet_round_id), (int) $existing->reward_cents];
            }

            $day = $kind === 'daily' ? $this->businessDate() : null;
            if ($day !== null) {
                abort_if(DB::table('red_packet_claims')->where(['member_id' => $owner->id, 'business_date' => $day])->exists(),
                    409, '今日已拆过免费红包。');
            }

            $round = RedPacketRound::query()->whereBelongsTo($owner)->whereNull('closed_at')->lockForUpdate()->first();
            abort_if($round === null || $round->frozen_cents > 0 || $round->balance_cents >= $round->threshold_cents,
                409, '当前没有可继续拆红包的轮次。');
            $rule = RedPacketRule::query()->latest('id')->firstOrFail();
            if ($kind === 'daily') {
                $reward = random_int($rule->daily_min_cents, $rule->daily_max_cents);
                $round->forceFill(['balance_cents' => $round->balance_cents + $reward])->save();
                $this->ledger->record($round, 'daily', $reward, calculation: ['rule_id' => $rule->id, 'business_date' => $day]);
            } else {
                $reward = $this->invitations->claim($owner, $round, $rule);
            }

            DB::table('red_packet_claims')->insert($key + [
                'business_date' => $day, 'red_packet_round_id' => $round->id, 'reward_cents' => $reward, 'created_at' => now(),
            ]);

            return [$round, $reward];
        }, 3);
    }

    private function businessDate(): string
    {
        $now = now()->utc();

        return $now->setTimezone($this->clock->current($now))->toDateString();
    }
}
