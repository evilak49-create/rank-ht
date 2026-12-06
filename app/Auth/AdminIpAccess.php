<?php

namespace App\Auth;

use App\Http\Cloudflare;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

final class AdminIpAccess
{
    public function allows(User $user, Request $request): bool
    {
        $rules = $user->admin_allowed_ips;
        if ($rules === null) {
            return true;
        }

        $ip = $this->clientIp($request);

        return $ip !== null && IpUtils::checkIp($ip, $rules);
    }

    public function clientIp(Request $request): ?string
    {
        $ip = $this->normalize($request->server('REMOTE_ADDR'));
        $trustedEdges = [...Cloudflare::PROXIES, ...config('admin_access.trusted_edge_proxies', [])];
        if ($ip !== null && IpUtils::checkIp($ip, $trustedEdges)) {
            $ip = $this->normalize($request->header('CF-Connecting-IP'));
        }

        return $ip;
    }

    public static function validRule(string $rule): bool
    {
        [$address, $prefix] = array_pad(explode('/', $rule, 2), 2, null);
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $prefix === null || (ctype_digit($prefix) && (int) $prefix > 0
            && (int) $prefix <= (str_contains($address, ':') ? 128 : 32));
    }

    private function normalize(mixed $value): ?string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($value);
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed);
    }
}
