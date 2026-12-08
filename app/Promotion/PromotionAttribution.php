<?php

namespace App\Promotion;

use App\Activities\BusinessClock;
use App\Auth\RegistrationOrigin;
use App\Models\PromotionChannel;
use App\Models\SiteDomain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class PromotionAttribution
{
    private const COOKIE = 'promotion_visit';

    private const DAYS = 30;

    public function __construct(private readonly BusinessClock $clock, private readonly PromotionTracking $tracking) {}

    public function visit(Request $request, PromotionChannel $channel): RedirectResponse
    {
        $domainChannel = $this->domainChannel($request);
        if ($domainChannel !== null && ! $domainChannel->is($channel) && $channel->site_domain_id !== null
            && $channel->promotion_host !== null
            && $this->rootHost($request->getHost()) !== $this->rootHost($channel->promotion_host)) {
            $target = $channel->promotionUrl().'/go/'.$channel->code;
            $query = $request->getQueryString();

            return redirect($query === null ? $target : $target.'?'.$query)->header('Cache-Control', 'private, no-store');
        }
        $channel = $domainChannel ?? $channel;
        if ($channel->trashed()) {
            return redirect('/')->header('Cache-Control', 'private, no-store');
        }
        [, $facebookClick, $cookie] = $this->recordVisit($request, $channel, $request->query());

        return redirect($facebookClick === null ? '/' : '/?fbclid='.rawurlencode($facebookClick))
            ->header('Cache-Control', 'private, no-store')->withCookie($cookie);
    }

    /** @return array{?string, ?Cookie} */
    public function landing(Request $request): array
    {
        $channel = $this->domainChannel($request);
        if ($channel === null) {
            return [$this->clickId($request), null];
        }
        if ($channel->trashed()) {
            return [null, null];
        }

        $parameters = [];
        $referrer = parse_url((string) $request->header('Referer'));
        if (strtolower($referrer['host'] ?? '') === $request->getHost()) {
            parse_str($referrer['query'] ?? '', $parameters);
        }
        $parameters = Arr::only($parameters, ['fbclid', 'kwai_click_id', 'click_id', 'clickid']);
        [$click, , $cookie] = $this->recordVisit($request, $channel, $parameters, reuseClick: true);

        return [$click, $cookie];
    }

    /** @return array{?string, ?string, Cookie} */
    private function recordVisit(Request $request, PromotionChannel $channel, array $parameters, bool $reuseClick = false): array
    {
        $instant = now()->utc();
        $date = $instant->copy()->setTimezone($this->clock->current($instant))->toDateString();
        [$visitor, , $previousClickAt] = $this->read($request);
        $visitor = Str::isUuid($visitor) ? $visitor : (string) Str::uuid();

        $ip = RegistrationOrigin::clientIp($request);
        if ($ip !== null) {
            DB::table('promotion_visits')->insertOrIgnore([
                'promotion_channel_id' => $channel->id,
                'business_date' => $date,
                'visitor_id' => (string) Str::uuid(),
                'ip_fingerprint' => hash_hmac('sha256', 'promotion-visit:'.$channel->id.':'.$ip, config('app.key')),
            ]);
        }

        $previous = $reuseClick ? $this->clickId($request, $channel->id) : null;
        [$click, $facebookClick] = $parameters === [] && $previous !== null
            ? [$previous, null]
            : $this->tracking->click($parameters, $channel, $visitor);
        $click ??= $previous;
        $clickedAt = $previous !== null && $click === $previous ? $previousClickAt : $instant->timestamp;

        return [$click, $facebookClick, cookie(
            self::COOKIE,
            implode(':', [$visitor, $channel->id, $clickedAt, $click ?? '']),
            self::DAYS * 1440,
            secure: $request->isSecure() || str_starts_with(config('app.url'), 'https://'),
            sameSite: 'lax',
        )];
    }

    public function channelId(Request $request): ?int
    {
        if ($channel = $this->domainChannel($request)) {
            return $channel->trashed() ? null : $channel->id;
        }

        [, $channel, $clicked] = $this->read($request);
        if (! ctype_digit($channel) || ! ctype_digit($clicked) || (int) $clicked <= now()->subDays(self::DAYS)->timestamp) {
            return null;
        }

        return PromotionChannel::query()->whereKey((int) $channel)->value('id');
    }

    public function clickId(Request $request, ?int $expectedChannelId = null): ?string
    {
        [, $channel, $clicked, $click] = $this->read($request);
        if (! ctype_digit($channel) || ! ctype_digit($clicked) || (int) $clicked <= now()->subDays(self::DAYS)->timestamp || ! Str::isUuid($click)
            || ($expectedChannelId !== null && (int) $channel !== $expectedChannelId)) {
            return null;
        }

        return DB::table('promotion_clicks')->where('promotion_channel_id', (int) $channel)->where('id', $click)
            ->whereIn('promotion_channel_id', PromotionChannel::query()->select('id'))->value('id');
    }

    private function domainChannel(Request $request): ?PromotionChannel
    {
        $host = rtrim($request->getHost(), '.');
        $root = $this->rootHost($host);
        $domains = SiteDomain::query()->where('purpose', SiteDomain::CHANNEL)->with('promotionChannel');
        $rootChannel = (clone $domains)->where('host', $root)->first()?->promotionChannel;
        if ($rootChannel !== null || $root === $host) {
            return $rootChannel;
        }

        return $domains->where('host', $host)->first()?->promotionChannel;
    }

    private function rootHost(string $host): string
    {
        $host = rtrim($host, '.');

        return substr_count($host, '.') < 2 ? $host : (RegistrableDomain::fromHost($host) ?? $host);
    }

    private function read(Request $request): array
    {
        return array_pad(explode(':', (string) $request->cookie(self::COOKIE), 4), 4, '');
    }
}
