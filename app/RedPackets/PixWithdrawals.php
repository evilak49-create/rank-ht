<?php

namespace App\RedPackets;

use App\Models\Member;
use App\Models\PixPayoutChannel;
use App\Models\PixTask;
use App\Models\PixWithdrawal;
use App\Models\RedPacketRound;
use App\Models\User;
use App\Points\CashBalance;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PixWithdrawals
{
    private const MANUAL_CHANNEL = '人工 Pix 转账';

    private const SIMULATOR_CHANNEL = 'Pix 模拟渠道（测试）';

    public function __construct(
        private readonly RedPackets $packets,
        private readonly RedPacketLedger $ledger,
        private readonly PixChannel $channel,
        private readonly CashBalance $cash,
        private readonly PixChannelBalances $balances,
        private readonly ExternalPixChannel $external,
    ) {}

    public function submit(Member $member, string $request, ?int $amount = null): PixWithdrawal
    {
        return DB::transaction(function () use ($member, $request, $amount): PixWithdrawal {
            $owner = $this->packets->lockActive($member);
            $request = strtolower($request);
            $existing = PixWithdrawal::query()->whereBelongsTo($owner)->where('request_id', $request)->first();
            if ($existing !== null) {
                abort_if(($existing->red_packet_round_id === null) !== ($amount !== null)
                    || ($amount !== null && $existing->amount_cents !== $amount), 409, '提现申请内容已变更。');

                return $existing;
            }

            abort_if($amount === null && ! $this->channel->isAvailable()
                && ! PixPayoutChannel::query()->where('enabled', true)->whereNotNull('configuration')
                    ->whereIn('driver', array_keys(ExternalPixChannel::PROVIDERS))->exists(), 503, 'Pix 出款暂未开放。');
            abort_if($owner->pix_cpf === null || blank($owner->pix_recipient_name), 422, '请先填写 Pix 收款账户的真实姓名和 CPF ID。');
            $round = null;
            if ($amount === null) {
                $round = RedPacketRound::query()->whereBelongsTo($owner)->whereNull('closed_at')->lockForUpdate()->first();
                abort_if($round === null || $round->balance_cents < $round->threshold_cents || $round->frozen_cents !== 0, 409, '当前红包余额不可提现。');
            }

            $order = PixWithdrawal::create([
                'order_number' => (string) Str::uuid(), 'request_id' => $request, 'member_id' => $owner->id,
                'red_packet_round_id' => $round?->id, 'amount_cents' => $amount ?? $round->balance_cents,
                'cpf_snapshot' => $owner->pix_cpf, 'recipient_name_snapshot' => $owner->pix_recipient_name, 'status' => 'pending',
            ]);
            if ($round === null) {
                $this->cash->holdWithdrawal($owner, $order->amount_cents, $order->id);
            } else {
                $round->forceFill(['frozen_cents' => $order->amount_cents])->save();
                $this->ledger->record($round, 'freeze', $order->amount_cents, withdrawalId: $order->id);
            }
            $this->event($order, 'submitted');

            return $order;
        }, 3);
    }

    public function payoutOptions(PixWithdrawal $order): array
    {
        return PixPayoutChannel::query()->where('enabled', true)
            ->whereIn('driver', array_keys(ExternalPixChannel::PROVIDERS))->orderBy('id')->get()
            ->filter(fn (PixPayoutChannel $channel): bool => $this->supportsAmount($channel, $order))
            ->mapWithKeys(fn (PixPayoutChannel $channel): array => ['provider:'.$channel->id => $channel->name])->all();
    }

    public function previewBalance(PixWithdrawal $order, User $operator, string $selection): ?int
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $channel = $this->selectedProvider($selection);
        if ($channel === null || $channel->driver === 'manual' || ! $this->supportsAmount($channel, $order)) {
            return null;
        }

        return $this->balances->lookup($channel);
    }

    public function approveCallbackPayout(PixWithdrawal $order, User $operator, string $selection, ?string $recipientName): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $this->approve($order, $operator, $selection, $recipientName, callbackRequired: true);
    }

    public function approve(PixWithdrawal $order, User $operator, ?string $selection = null, ?string $recipientName = null, bool $callbackRequired = false): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        if ($order->fresh()?->status !== 'pending') {
            return;
        }

        $selected = $this->selectedProvider($selection);
        $configuration = null;
        if ($selected !== null && $selected->driver !== 'manual') {
            if (! $this->supportsAmount($selected, $order)) {
                throw ValidationException::withMessages(['channel' => '该渠道不可用或订单金额超出渠道范围。']);
            }
            $name = Validator::make(['recipient_name' => trim($order->recipient_name_snapshot ?? $recipientName ?? '')], [
                'recipient_name' => ['required', 'string', 'max:120', 'not_regex:/[[:cntrl:]]/'],
            ])->validate()['recipient_name'];
            $available = $this->balances->lookup($selected);
            if ($available !== null && $available < $order->amount_cents) {
                throw ValidationException::withMessages(['channel' => '三方可用余额不足']);
            }
            $configuration = [...$selected->configuration, 'recipient_name' => $name];
        }

        if ($callbackRequired && $configuration === null) {
            throw ValidationException::withMessages(['channel' => '请选择可用的三方出款渠道。']);
        }

        $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member) use ($operator, $selection, $selected, $configuration): void {
            if ($current->status !== 'pending') {
                return;
            }
            abort_if($member->disabled_at !== null, 409, '会员账号已禁用。');

            if ($selection === null) {
                $selection = $this->channel->isAvailable() ? 'simulator' : 'manual';
                abort_if($selection === 'manual' && $round !== null, 503, '请选择红包的 Pix 出款渠道。');
            }
            $provider = $selected === null ? null : PixPayoutChannel::query()->where('enabled', true)->lockForUpdate()->find($selected->id);
            if ($selected !== null && ($provider === null || $provider->driver !== $selected->driver
                || $provider->getRawOriginal('configuration') !== $selected->getRawOriginal('configuration')
                || ! $this->supportsAmount($provider, $current))) {
                throw ValidationException::withMessages(['channel' => '出款渠道已变更，请重新选择。']);
            }
            $automated = $configuration !== null || ($selection === 'simulator' && $this->channel->isAvailable());
            $channelName = match (true) {
                $provider !== null => $provider->name,
                $automated => self::SIMULATOR_CHANNEL,
                $selection === 'manual' && $round === null => self::MANUAL_CHANNEL,
                default => throw ValidationException::withMessages(['channel' => '请选择可用的出款渠道。']),
            };

            $payoutNumber = $configuration === null ? null : (string) Str::uuid();
            if (($configuration['driver'] ?? null) === 'u2cpay') {
                $configuration['merchant_order_no'] = $payoutNumber;
            }
            $current->forceFill([
                'status' => 'processing', 'reviewer_id' => $operator->id, 'reviewed_at' => now(),
                'payout_channel_id' => $provider?->id, 'payout_channel_name' => $channelName,
                'payout_configuration' => $configuration,
                'payout_number' => $payoutNumber,
            ])->save();
            if ($automated) {
                $current->task()->create(['next_run_at' => now()]);
            }
            $this->event($current, $automated ? 'approved' : 'manual_approved', $operator);
        });
    }

    private function selectedProvider(?string $selection): ?PixPayoutChannel
    {
        if ($selection === null || ! preg_match('/\Aprovider:([1-9][0-9]{0,18})\z/', $selection, $matches)) {
            return null;
        }

        return PixPayoutChannel::query()->where('enabled', true)->find($matches[1]);
    }

    private function supportsAmount(PixPayoutChannel $channel, PixWithdrawal $order): bool
    {
        if ($channel->driver === 'manual') {
            return true;
        }

        $config = $channel->configuration;

        return isset(ExternalPixChannel::PROVIDERS[$channel->driver])
            && ($config['driver'] ?? null) === $channel->driver
            && $order->amount_cents >= ($config['min_cents'] ?? 1)
            && $order->amount_cents <= ($config['max_cents'] ?? PHP_INT_MAX);
    }

    public function reject(PixWithdrawal $order, User $operator, string $reason): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $reason = Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'max:300']])->validate()['reason'];
        $this->closeWithoutPayout($order, $operator, 'rejected', $reason);
    }

    public function cancel(PixWithdrawal $order, User $operator): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $this->closeWithoutPayout($order, $operator, 'cancelled');
    }

    public function cancelUnacceptedU2cPayout(PixWithdrawal $order, User $operator): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $order = $order->fresh(['task', 'payoutChannel']);
        $unavailable = '该笔出款已变化，或已有可核对的渠道结果。请刷新后检查。';
        if (! $order?->canCancelUnacceptedU2cPayout($order->task)) {
            throw ValidationException::withMessages(['channel' => $unavailable]);
        }
        $startedAt = $order->task->send_started_at;
        // Older recovery jobs could also record result_unknown after the send lease expired.
        $sendReturned = DB::table('pix_events')->where('pix_withdrawal_id', $order->id)->where('event', 'result_unknown')
            ->where('created_at', '>=', $startedAt)->where('created_at', '<', $startedAt->copy()->addMinutes(PixDelivery::SEND_LEASE_MINUTES))
            ->exists();
        if (! $sendReturned) {
            throw ValidationException::withMessages(['channel' => '未确认原出款任务已经结束，暂不能取消。']);
        }

        try {
            $missing = $this->external->u2cOrderIsMissing($order);
        } catch (ConnectionException) {
            $missing = false;
        }
        if (! $missing) {
            throw ValidationException::withMessages(['channel' => 'U2Cpay 未确认原出款单不存在，暂不能取消。']);
        }

        $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($order, $operator, $unavailable): void {
            if (! $current->canCancelUnacceptedU2cPayout($task) || $current->payout_number !== $order->payout_number
                || $current->getRawOriginal('payout_configuration') !== $order->getRawOriginal('payout_configuration')) {
                throw ValidationException::withMessages(['channel' => $unavailable]);
            }

            $this->event($current, 'u2cpay_attempt_cancelled', $operator, $current->payout_number);
            $task->delete();
            $current->forceFill([
                'status' => 'pending', 'reviewer_id' => null, 'reviewed_at' => null, 'review_reason' => null,
                'payout_channel_id' => null, 'payout_channel_name' => null, 'payout_configuration' => null, 'payout_number' => null,
            ])->save();
        });
    }

    private function closeWithoutPayout(PixWithdrawal $order, User $operator, string $status, ?string $reason = null): void
    {
        $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($operator, $status, $reason): void {
            if ($current->status === $status) {
                return;
            }
            abort_unless($current->canCloseWithoutPayout($task), 409, '该订单已结单或正在渠道出款。');

            abort_if($status === 'rejected' && $member->disabled_at !== null, 409, '会员账号已禁用。');
            $current->forceFill(['reviewer_id' => $operator->id, 'reviewed_at' => now(), 'review_reason' => $reason]);
            $this->finish($current, $round, $member, $task, $status);
            $this->event($current, $status === 'rejected' ? 'rejected_deducted' : 'cancelled', $operator);
        });
    }

    public function confirmManualTransfer(PixWithdrawal $order, User $operator, string $reference): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $reference = strtoupper(trim($reference));
        Validator::make(['reference' => $reference], ['reference' => ['required', 'max:190', 'regex:/\A[A-Z0-9._-]+\z/']])->validate();

        try {
            $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($operator, $reference): void {
                abort_unless($current->usesManualPayout($task), 409, '该订单不适用人工出款。');
                if ($current->status === 'paid' && $current->manual_transfer_reference === $reference) {
                    return;
                }
                abort_unless($current->status === 'processing', 409, '该订单尚未审核或已结单。');
                $current->forceFill(['manual_transfer_reference' => $reference]);
                $this->finish($current, $round, $member, null, 'paid', $reference);
                $this->event($current, 'paid_manually', $operator);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reference' => '该出款流水号已登记。']);
        }
    }

    public function resume(PixWithdrawal $order, User $operator): void
    {
        abort_unless($operator->hasPermission('pix.resume'), 403);
        $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($operator): void {
            abort_unless($current->status === 'processing' && $task?->paused_at !== null && $task->send_started_at === null, 409);
            abort_if($member->disabled_at !== null, 409, '会员账号已禁用。');
            abort_unless($current->payout_configuration !== null || $this->channel->isAvailable(), 503, 'Pix 出款暂未开放。');
            $task->forceFill(['paused_at' => null, 'next_run_at' => now()])->save();
            $this->event($current, 'resumed', $operator);
        });
    }

    public function requestLookup(PixWithdrawal $order, User $operator): void
    {
        abort_unless($operator->hasPermission('pix.review'), 403);
        $this->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($operator): void {
            abort_unless($current->canRequestLookup($task), 409);
            abort_unless($current->payout_configuration !== null || $this->channel->isAvailable(), 503, 'Pix 出款暂未开放。');
            $task->forceFill(['next_run_at' => now()])->save();
            $this->event($current, 'lookup_requested', $operator);
        });
    }

    public function withLockedOrder(PixWithdrawal $order, Closure $operation): mixed
    {
        return DB::transaction(function () use ($order, $operation): mixed {
            $member = Member::query()->lockForUpdate()->findOrFail($order->member_id);
            $round = $order->red_packet_round_id === null ? null : RedPacketRound::query()->lockForUpdate()->findOrFail($order->red_packet_round_id);
            $current = PixWithdrawal::query()->lockForUpdate()->findOrFail($order->id);

            return $operation($current, $round, $member, $current->task()->lockForUpdate()->first());
        }, 3);
    }

    public function finish(PixWithdrawal $order, ?RedPacketRound $round, Member $member, ?PixTask $task, string $status, ?string $reference = null): void
    {
        $paid = $status === 'paid';
        $rejectionDeducted = $status === 'rejected';
        $deduct = $paid || $rejectionDeducted;
        if ($round === null) {
            $this->cash->finishWithdrawal($member, $order->amount_cents, $order->id, $deduct);
        } else {
            $round->forceFill([
                'balance_cents' => $round->balance_cents - ($deduct ? $order->amount_cents : 0),
                'frozen_cents' => 0, 'closed_at' => $deduct ? now() : null,
            ])->save();
            $this->ledger->record($round, $deduct ? $status : 'released', $order->amount_cents, withdrawalId: $order->id);
        }
        $order->forceFill([
            'status' => $status, 'paid_at' => $paid ? now() : null, 'channel_reference' => $reference,
            'rejection_deducted' => $rejectionDeducted,
        ])->save();
        $task?->forceFill(['next_run_at' => null, 'lease_key' => null, 'lease_until' => null])->save();
    }

    public function event(PixWithdrawal $order, string $event, ?User $actor = null, ?string $payoutNumber = null): void
    {
        DB::table('pix_events')->insert([
            'pix_withdrawal_id' => $order->id, 'user_id' => $actor?->id, 'event' => $event,
            'payout_number' => $payoutNumber, 'created_at' => now(),
        ]);
    }
}
