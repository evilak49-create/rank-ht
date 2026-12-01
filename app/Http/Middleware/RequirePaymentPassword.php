<?php

namespace App\Http\Middleware;

use App\Auth\PaymentPassword;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class RequirePaymentPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $member = $request->user();
        if ($member->payment_password === null) {
            return response()->json(['code' => 'payment_password_not_set', 'message' => '请先设置支付密码。'], 422);
        }

        $key = 'payment-password:'.$member->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['code' => 'payment_password_locked', 'message' => '尝试次数过多，请稍后再试。'], 429)
                ->header('Retry-After', RateLimiter::availableIn($key));
        }
        if (! PaymentPassword::matches($member, $request->input('payment_password'))) {
            RateLimiter::hit($key, 300);

            return response()->json(['code' => 'payment_password_invalid', 'message' => '请输入正确的支付密码。'], 422);
        }

        RateLimiter::clear($key);

        return $next($request);
    }
}
