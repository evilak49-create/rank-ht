<?php

namespace App\Auth;

use App\Models\Member;
use Illuminate\Support\Facades\Hash;

class PaymentPassword
{
    public const PATTERN = '/\A[0-9]{6}\z/';

    public static function matches(Member $member, #[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1
            && $member->payment_password !== null && Hash::check($value, $member->payment_password);
    }
}
