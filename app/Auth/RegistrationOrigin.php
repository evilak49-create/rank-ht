<?php

namespace App\Auth;

use App\Http\Cloudflare;
use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\IpUtils;

class RegistrationOrigin
{
    public const COOKIE = 'member_registration_device';

    public function __construct(
        public readonly ?string $ip,
        public readonly ?string $country,
        private readonly string $device,
        private readonly bool $knownDevice,
    ) {}

    public static function fromRequest(Request $request): self
    {
        [$ip, $trusted] = self::connection($request);
        $country = null;
        if ($trusted) {
            $edgeCountry = strtoupper((string) $request->header('CF-IPCountry'));
            $country = $edgeCountry !== 'XX' && preg_match('/\A[A-Z]{2}\z/', $edgeCountry) ? $edgeCountry : null;
        }
        $device = $request->cookie(self::COOKIE);
        $knownDevice = is_string($device) && preg_match('/\A[a-zA-Z0-9]{64}\z/', $device) === 1;

        return new self(
            $ip,
            $country,
            $knownDevice ? $device : Str::random(64),
            $knownDevice,
        );
    }

    public static function clientIp(Request $request): ?string
    {
        return self::connection($request)[0];
    }

    /** @return array{?string, bool} */
    private static function connection(Request $request): array
    {
        $remote = (string) $request->server('REMOTE_ADDR');
        $trusted = IpUtils::checkIp($remote, [...Cloudflare::PROXIES, ...config('services.registration.trusted_edge_proxies', [])]);
        $ip = $trusted ? $request->header('CF-Connecting-IP') : $remote;
        $binaryIp = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($binaryIp !== false && strlen($binaryIp) === 16 && substr($binaryIp, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $binaryIp = substr($binaryIp, 12);
        }

        return [$binaryIp === false ? null : inet_ntop($binaryIp), $trusted];
    }

    public function cookie(): Cookie
    {
        return cookie(self::COOKIE, $this->device, 60 * 24 * 365 * 5, '/api/v1', null, null, true);
    }

    public function attributes(): array
    {
        return [
            'registration_ip' => $this->ip,
            'registration_device_hash' => hash('sha256', $this->device),
        ];
    }

    // The caller locks the singleton verification settings before counting and inserting.
    public function enforceLimits(object $settings): void
    {
        if ($settings->device_registration_limit !== null && ! $this->knownDevice) {
            throw ValidationException::withMessages(['phone' => '无法识别当前浏览器，请启用 Cookie 并刷新注册页后再试。']);
        }
        $limits = [
            'registration_ip' => [$this->ip, $settings->ip_registration_limit, '此 IP 的历史注册数量已达上限。'],
            'registration_device_hash' => [$this->attributes()['registration_device_hash'], $settings->device_registration_limit, '此设备的历史注册数量已达上限。'],
        ];

        foreach ($limits as $column => [$identity, $limit, $message]) {
            if ($identity !== null && $limit !== null && Member::query()->where($column, $identity)->count() >= (int) $limit) {
                throw ValidationException::withMessages(['phone' => $message]);
            }
        }
    }
}
