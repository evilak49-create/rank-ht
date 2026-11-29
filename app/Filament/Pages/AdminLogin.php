<?php

namespace App\Filament\Pages;

use App\Auth\AdminCredentials;
use App\Auth\AdminAuthenticatorSession;
use App\Auth\AdminIpAccess;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class AdminLogin extends Login
{
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $user = Filament::auth()->user();
        if ($response !== null && $user instanceof User) {
            session()->put(AdminAuthenticatorSession::KEY, AdminAuthenticatorSession::proof($user));
        }

        return $response;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return $user instanceof User && parent::isUserAllowedToAccessPanel($user)
            && app(AdminIpAccess::class)->allows($user, request());
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('username')
                ->label('账号')
                ->autocomplete('username')
                ->autofocus()
                ->required()
                ->rules(AdminCredentials::USERNAME_RULES),
            $this->getPasswordFormComponent(),
        ]);
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'username' => strtolower($data['username']),
            'password' => $data['password'],
        ];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages(['data.username' => '账号或密码错误。']);
    }
}
