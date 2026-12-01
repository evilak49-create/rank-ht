<?php

namespace App\Http\Controllers;

use App\Auth\MemberPassword;
use App\Auth\PaymentPassword;
use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PaymentPasswordController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => ['is_set' => $request->user()->payment_password !== null]]);
    }

    public function save(Request $request): Response
    {
        $data = $request->validate([
            'password' => 'sometimes|'.MemberPassword::RULE,
            'payment_password' => ['required', 'string', 'confirmed', 'regex:'.PaymentPassword::PATTERN],
            'current_payment_password' => ['nullable', 'string', 'regex:'.PaymentPassword::PATTERN],
        ]);
        $member = $request->user();

        DB::transaction(function () use ($member, $data): void {
            $current = Member::query()->lockForUpdate()->findOrFail($member->id);
            abort_if($current->disabled_at !== null || $member->session_version !== $current->session_version, 401);
            if ($current->payment_password !== null) {
                if (! isset($data['password'])) {
                    throw ValidationException::withMessages(['password' => '修改已设置的支付密码需要验证登录密码。']);
                }
                MemberPassword::validateBytes($data['password']);
                if (! Hash::check($data['password'], $current->password)) {
                    throw ValidationException::withMessages(['password' => '登录密码错误。']);
                }
                if (! PaymentPassword::matches($current, $data['current_payment_password'] ?? null)) {
                    throw ValidationException::withMessages(['current_payment_password' => '当前支付密码错误。']);
                }
            }

            $current->forceFill(['payment_password' => Hash::make($data['payment_password'])])->save();
        }, 3);

        return response()->noContent();
    }
}
