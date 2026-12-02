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
            $query = Member::query();
            if (strlen($code) <= 19 && ctype_digit($code)) {
                $id = filter_var($code, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $query->whereKey($id === false ? null : $id);
            } else {
                $query->where('invite_code', strtolower($code));
            }
            $inviter = $query->lockForUpdate()->first();
            if ($inviter === null || $inviter->is($invitee)) {
                throw ValidationException::withMessages(['invite_code' => '邀请链接无效。']);
            }

            RedPacketInvite::query()->firstOrCreate(['invitee_id' => $invitee->id], ['inviter_id' => $inviter->id]);
        }, 3);
    }

    public function eligible(Builder $invites, RedPacketRule $rule): Builder
    {
        $needsDeposit = in_array('deposit', $rule->inviteRequirements(), true);

        return $invites->whereHas('invitee.platformBindings', function (Builder $bindings) use ($needsDeposit): void {
            if ($needsDeposit) {
                $bindings->whereExists(function ($recharges): void {
                    $recharges->selectRaw('1')->from('platform_recharges')
                        ->whereColumn('platform_recharges.platform_binding_id', 'platform_bindings.id')
                        ->where('platform_recharges.amount_cents', '>', 0)
                        ->whereColumn('platform_recharges.recharged_at', '>', 'platform_bindings.created_at');
                });
            }
        });
    }

    public function pending(Member $member, RedPacketRule $rule): Builder
    {
        return $this->eligible(
            RedPacketInvite::query()->where('inviter_id', $member->id)->whereNull('settled_at'),
            $rule,
        );
    }

    // The caller holds the member and active round locks.
    public function claim(Member $member, RedPacketRound $round, RedPacketRule $rule): int
    {
        $invite = $this->pending($member, $rule)->oldest('id')->lockForUpdate()->first();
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
