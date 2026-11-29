<?php

namespace App\Auth;

use App\Models\User;

final class AdminAuthenticatorSession
{
    public const KEY = 'admin_authenticator_proof';

    public static function proof(User $user): ?string
    {
        $secret = $user->getAppAuthenticationSecret();

        return $secret === null ? null : hash('sha256', $user->id."\n".$secret);
    }
}
