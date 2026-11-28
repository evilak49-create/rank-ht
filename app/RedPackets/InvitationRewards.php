<?php

namespace App\RedPackets;

use App\Models\Member;
use App\Models\RedPacketInvite;
use App\Models\RedPacketRound;
use App\Models\RedPacketRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvitationRewards
{
    public function __construct(private readonly RedPacketLedger $ledger) {}

    public function register(Member $invitee, string $code): void
    {
        DB::transaction(function () use ($invitee, $code): void {
            $inviter = Member::query()->where('invite_code', strtolower($code))->lockForUpdate()->first();
            if ($inviter === null || $inviter->is($invitee)) {
                throw ValidationException::withMessages(['invite_code' => '邀请链接无效。']);
            }

            RedPacketInvite::query()->firstOrCreate(['invitee_id' => $invitee->id], ['inviter_id' => $inviter->id]);
        }, 3);
    }

    public function pending(Member $member): Builder
    {
        return RedPacketInvite::query()->where('inviter_id', $member->id)->whereNull('settled_at');
    }

    // The caller holds the member and active round locks.
    public function claim(Member $member, RedPacketRound $round, RedPacketRule $rule): int
    {
        $invite = $this->pending($member)->oldest('id')->lockForUpdate()->first();
        abort_if($invite === null, 409, '当前没有待拆邀请红包。');

        $remaining = $round->threshold_cents - $round->balance_cents;
        $ratios = $rule->ratios();
        $bps = $remaining < 10 ? null : random_int($ratios['invite_min'], $ratios['invite_max']);
        $reward = $bps === null ? $remaining : max(1, intdiv($remaining * $bps, 10000));
        $round->forceFill(['balance_cents' => $round->balance_cents + $reward])->save();
        $invite->forceFill(['red_packet_round_id' => $round->id, 'reward_cents' => $reward, 'settled_at' => now()])->save();
        $this->ledger->record($round, 'invite', $reward, inviteId: $invite->id, calculation: [
            'remaining_before' => $remaining, 'method' => $bps === null ? 'tail' : 'percentage', 'bps' => $bps,
            'ratio_rule_id' => $rule->id,
        ]);

        return $reward;
    }
}
