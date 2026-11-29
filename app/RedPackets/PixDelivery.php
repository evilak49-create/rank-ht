<?php

namespace App\RedPackets;

use App\Models\Member;
use App\Models\PixTask;
use App\Models\PixWithdrawal;
use App\Models\RedPacketRound;
use Illuminate\Support\Str;
use Throwable;

class PixDelivery
{
    public const SEND_LEASE_MINUTES = 5;

    public function __construct(
        private readonly PixWithdrawals $withdrawals,
        private readonly PixChannel $channel,
        private readonly ExternalPixChannel $external,
    ) {}

    public function process(int $id): void
    {
        $order = PixTask::query()->find($id)?->withdrawal;
        if ($order === null || ($order->payout_configuration === null && ! $this->channel->isAvailable())) {
            return;
        }

        $claim = $this->withdrawals->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($id): ?array {
            if ($task?->id !== $id || ! in_array($current->status, ['processing', 'unresolved'], true) || $task->paused_at !== null
                || $task?->next_run_at === null || $task->next_run_at->isFuture() || $task->lease_until?->isFuture()) {
                return null;
            }

            $send = $task->send_started_at === null;
            if (! $send && $current->payout_number !== null && ($current->payout_configuration['driver'] ?? null) !== 'winwinpay') {
                if (($current->payout_configuration['driver'] ?? null) === 'u2cpay') {
                    $task->forceFill(['needs_review_at' => now()]);
                }
                $this->recordExternalSubmission($current, $task, new PixResult('unknown'));

                return null;
            }

            if ($send && $member->disabled_at !== null) {
                $task->forceFill(['paused_at' => now(), 'next_run_at' => null])->save();
                $this->withdrawals->event($current, 'paused');

                return null;
            }

            $key = (string) Str::uuid();
            $task->forceFill([
                'lease_key' => $key, 'lease_until' => now()->addMinutes(self::SEND_LEASE_MINUTES),
                'send_started_at' => $task->send_started_at ?? now(),
            ])->save();
            $this->withdrawals->event($current, $send ? 'send_started' : 'lookup_started');

            return [$current, $key, $send];
        });
        if ($claim === null) {
            return;
        }

        [$current, $key, $send] = $claim;
        $channel = $current->payout_configuration === null ? $this->channel : $this->external;
        try {
            $result = $send ? $channel->send($current) : $channel->lookup($current);
        } catch (Throwable) {
            $result = new PixResult('unknown');
        }

        $this->withdrawals->withLockedOrder($current, function (PixWithdrawal $order, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($key, $result, $send): void {
            if ($task?->lease_key !== $key) {
                return;
            }

            $winwinPay = ($order->payout_configuration['driver'] ?? null) === 'winwinpay';
            if ($order->payout_number !== null && (! $winwinPay || $send)) {
                $this->recordExternalSubmission($order, $task, $result);
            } else {
                $this->applyResult($order, $round, $member, $task, $result);
            }
        });
    }

    private function recordExternalSubmission(PixWithdrawal $order, PixTask $task, PixResult $result): void
    {
        $submitted = $result->status === 'submitted';
        $order->forceFill([
            'status' => $submitted ? 'processing' : 'unresolved',
            'channel_reference' => $order->channel_reference ?? $result->reference,
        ])->save();
        $task->forceFill([
            'next_run_at' => ($order->payout_configuration['driver'] ?? null) === 'winwinpay' ? now()->addMinutes(5) : null,
            'lease_key' => null, 'lease_until' => null,
        ])->save();
        $this->withdrawals->event($order, $submitted ? 'awaiting_callback' : 'result_unknown');
    }

    public function reconcileProviderCallback(PixWithdrawal $order, PixResult $result): void
    {
        $this->withdrawals->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($order, $result): void {
            abort_unless($current->payout_number === $order->payout_number, 409);
            if (($current->payout_configuration['driver'] ?? null) === 'winwinpay' && $current->channel_reference !== null) {
                abort_unless($current->channel_reference === $result->reference, 400);
            }

            if (! in_array($current->status, ['processing', 'unresolved'], true) || $task?->send_started_at === null) {
                return;
            }

            if ($result->status === 'unknown') {
                if ($current->callback_received_at === null) {
                    $current->forceFill(['callback_received_at' => now(), 'channel_reference' => $result->reference])->save();
                    $this->withdrawals->event($current, 'callback_pending');
                }

                return;
            }

            $current->forceFill(['callback_received_at' => now()]);
            $this->withdrawals->finish($current, $round, $member, $task, $result->status, $result->reference);
            $this->withdrawals->event($current, $result->status);
        });
    }

    public function reconcile(PixWithdrawal $order, PixResult $result): void
    {
        $this->withdrawals->withLockedOrder($order, function (PixWithdrawal $current, ?RedPacketRound $round, Member $member, ?PixTask $task) use ($result): void {
            if (in_array($current->status, ['processing', 'unresolved'], true) && $task?->send_started_at !== null) {
                $this->applyResult($current, $round, $member, $task, $result);
            }
        });
    }

    private function applyResult(PixWithdrawal $order, ?RedPacketRound $round, Member $member, PixTask $task, PixResult $result): void
    {
        $reference = $result->reference;
        $winwinPay = ($order->payout_configuration['driver'] ?? null) === 'winwinpay';
        if ($result->status === 'failed' || ($result->status === 'paid' && filled($reference) && strlen($reference) <= 190)) {
            $this->withdrawals->finish($order, $round, $member, $task, $result->status, $result->status === 'paid' || $winwinPay ? $reference : null);
            $this->withdrawals->event($order, $result->status);

            return;
        }

        $manualReview = $task->send_started_at->lte(now()->subDay());
        $status = $winwinPay && $reference !== null && ! $manualReview ? 'processing' : 'unresolved';
        $order->forceFill(['status' => $status]);
        if ($winwinPay && $reference !== null) {
            $order->channel_reference = $reference;
        }
        $order->save();
        $task->forceFill([
            'next_run_at' => $manualReview ? null : now()->addMinutes(5),
            'needs_review_at' => $manualReview ? ($task->needs_review_at ?? now()) : null,
            'lease_key' => null, 'lease_until' => null,
        ])->save();
        $this->withdrawals->event($order, $manualReview ? 'needs_review' : 'result_unknown');
    }
}
