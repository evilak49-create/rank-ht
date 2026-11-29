<?php

namespace App\Auth;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use SensitiveParameter;

class AdminAppAuthentication extends AppAuthentication
{
    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        parent::saveSecret($user, $secret);
        if ($user instanceof User && Filament::auth()->id() === $user->id) {
            session()->put(AdminAuthenticatorSession::KEY, AdminAuthenticatorSession::proof($user));
        }
    }
}
