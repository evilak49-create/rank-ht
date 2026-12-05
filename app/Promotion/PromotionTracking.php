<?php

namespace App\Promotion;

use App\Models\Member;
use App\Models\PointQuote;
use App\Models\PromotionChannel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use stdClass;

class PromotionTracking
{
    private const KWAI_EVENTS = ['view' => 'EVENT_CONTENT_VIEW', 'registration' => 'EVENT_COMPLETE_REGISTRATION', 'rebate' => 'EVENT_PURCHASE'];

    private const META_EVENTS = ['view' => 'PageView', 'registration' => 'CompleteRegistration', 'rebate' => 'Purchase'];

    public function click(Request $request, PromotionChannel $channel, string $visitor): array
    {
        $meta = $channel->meta_pixel_id;
        $facebookClick = $meta ? $this->clickParameter($request->query('fbclid'), 512) : null;
        $kwaiClick = $channel->kwai_pixel_id && $channel->kwai_access_token
            ? $this->clickParameter($request->query('kwai_click_id') ?? $request->query('click_id') ?? $request->query('clickid'), 10000) : null;
        if ($meta === null && $kwaiClick === null) {
            return [null, null];
        }

        $fingerprint = hash('sha256', json_encode([$meta, $facebookClick, $channel->kwai_pixel_id, $kwaiClick,
            $facebookClick === null && $kwaiClick === null ? $visitor : null], JSON_THROW_ON_ERROR));
        $id = (string) Str::uuid();
        DB::table('promotion_clicks')->insertOrIgnore([
            'id' => $id, 'promotion_channel_id' => $channel->id, 'fingerprint' => $fingerprint,
            'meta_pixel_id' => $meta, 'kwai_pixel_id' => $kwaiClick === null ? null : $channel->kwai_pixel_id,
            'kwai_click_id' => $kwaiClick === null ? null : Crypt::encryptString($kwaiClick), 'created_at' => now(),
        ]);

        return [DB::table('promotion_clicks')->where('promotion_channel_id', $channel->id)->where('fingerprint', $fingerprint)->value('id'), $facebookClick];
    }

    private function clickParameter(mixed $value, int $maxLength): ?string
    {
        return is_string($value) && strlen($value) <= $maxLength && preg_match('/\A[!-~]+\z/', $value)
            && ! str_starts_with($value, '__') ? $value : null;
    }

    public function view(string $clickId): ?array
    {
        $event = $this->record($clickId, 'view', $clickId);
        $activePixel = DB::table('promotion_clicks as clicks')->join('promotion_channels as channels', 'channels.id', '=', 'clicks.promotion_channel_id')
            ->whereNull('channels.deleted_at')->where('clicks.id', $clickId)
            ->whereColumn('clicks.meta_pixel_id', 'channels.meta_pixel_id')->value('clicks.meta_pixel_id');

        return $event ? $this->metaPayload($event, $activePixel) : null;
    }

    public function registered(Member $member): void
    {
        if ($member->promotion_click_id) {
            $this->record($member->promotion_click_id, 'registration', (string) $member->id, $member->id);
        }
    }

    public function rebated(Member $member, PointQuote $quote): void
    {
        $deposit = (int) ($quote->snapshot['deposit_cents'] ?? 0);
        if ($member->promotion_click_id && $quote->confirmed_at !== null && $quote->rebate_cents > 0 && $deposit > 0) {
            $this->record($member->promotion_click_id, 'rebate', (string) $quote->id, $member->id, $deposit);
        }
    }

    private function record(string $clickId, string $kind, string $reference, ?int $memberId = null, ?int $amount = null): ?stdClass
    {
        $click = $this->clickRecord($clickId);
        if ($click === null) {
            return null;
        }
        $event = [
            'id' => hash('sha256', 'qvip:'.$kind.':'.$reference), 'promotion_click_id' => $clickId,
            'member_id' => $memberId, 'kind' => $kind, 'amount_cents' => $amount,
        ];
        DB::table('promotion_conversion_events')->insertOrIgnore($event + [
            'created_at' => now(), 'kwai_next_attempt_at' => $click->kwai_pixel_id === null ? null : now(),
        ]);

        return (object) $event;
    }

    private function clickRecord(string $id): ?stdClass
    {
        return DB::table('promotion_clicks')->where('id', $id)
            ->whereIn('promotion_channel_id', PromotionChannel::query()->select('id'))->first();
    }

    public function pendingMeta(Member $member): array
    {
        return DB::table('promotion_conversion_events as events')->join('promotion_clicks as clicks', 'clicks.id', '=', 'events.promotion_click_id')
            ->join('promotion_channels as channels', 'channels.id', '=', 'clicks.promotion_channel_id')
            ->whereNull('channels.deleted_at')
            ->where('events.member_id', $member->id)->whereNull('events.meta_queued_at')
            ->whereColumn('channels.meta_pixel_id', 'clicks.meta_pixel_id')
            ->orderBy('events.created_at')->orderBy('events.id')->limit(25)
            ->get(['events.id', 'events.kind', 'events.amount_cents', 'clicks.meta_pixel_id'])
            ->map(fn (stdClass $event) => $this->metaPayload($event, $event->meta_pixel_id))->all();
    }

    public function acknowledgeMeta(Member $member, array $ids): void
    {
        DB::table('promotion_conversion_events')->where('member_id', $member->id)->whereIn('id', $ids)
            ->whereNull('meta_queued_at')->update(['meta_queued_at' => now()]);
    }

    private function metaPayload(stdClass $event, ?string $pixel): ?array
    {
        return $pixel === null ? null : [
            'pixel_id' => $pixel, 'event_name' => self::META_EVENTS[$event->kind], 'event_id' => $event->id,
            'parameters' => $event->amount_cents === null ? (object) [] : ['currency' => 'BRL', 'value' => $event->amount_cents / 100],
        ];
    }

    public function sendPendingKwai(): void
    {
        DB::table('promotion_conversion_events')->where('kwai_next_attempt_at', '<=', now())
            ->orderBy('kwai_next_attempt_at')->orderBy('id')->limit(30)->get()->each($this->sendKwai(...));
    }

    private function sendKwai(stdClass $event): void
    {
        $click = $this->clickRecord($event->promotion_click_id);
        $channel = $click === null ? null : PromotionChannel::find($click->promotion_channel_id);
        if (! $channel?->kwai_access_token || $channel->kwai_pixel_id !== $click->kwai_pixel_id || $click->kwai_click_id === null) {
            $this->updateKwai($event->id, ['kwai_next_attempt_at' => null]);

            return;
        }
        $attempt = $event->kwai_attempts + 1;
        try {
            $response = Http::timeout(5)->connectTimeout(2)->withOptions(['allow_redirects' => false])
                ->get('https://www.adsnebula.com/log/common/gapi', [
                    'access_token' => $channel->kwai_access_token, 'pixelId' => $click->kwai_pixel_id,
                    'clickid' => Crypt::decryptString($click->kwai_click_id), 'event_name' => self::KWAI_EVENTS[$event->kind],
                    'mmpcode' => 'PL', 'pixelSdkVersion' => '9.9.9', 'is_attributed' => 1,
                    'testFlag' => 'false', 'trackFlag' => 'false',
                ]);
            if ($response->successful() && $response->json('success') !== false && in_array($response->json('code'), [null, 0, '0'], true)) {
                $this->updateKwai($event->id, ['kwai_sent_at' => now(), 'kwai_next_attempt_at' => null, 'kwai_attempts' => $attempt]);

                return;
            }
        } catch (ConnectionException) {
            // The next scheduled attempt can retry an unavailable provider.
        }

        $this->updateKwai($event->id, [
            'kwai_attempts' => $attempt,
            'kwai_next_attempt_at' => $attempt >= 5 ? null : CarbonImmutable::now()->addMinutes(2 ** $attempt),
        ]);
    }

    private function updateKwai(string $id, array $fields): void
    {
        DB::table('promotion_conversion_events')->where('id', $id)->update($fields);
    }
}
