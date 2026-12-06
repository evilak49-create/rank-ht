<?php

namespace App\Filament\Pages;

use App\Auth\AdminCredentials;
use App\Auth\AdminAuthenticatorSession;
use App\Auth\AdminIpAccess;
use App\Filament\Resources\AdminAccountResource;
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
    private ?string $ipDenialMessage = null;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $this->ipDenialMessage = null;
        $response = parent::authenticate();
        $user = Filament::auth()->user();
        if ($response === null || ! $user instanceof User) {
            return $response;
        }

        session()->put(AdminAuthenticatorSession::KEY, AdminAuthenticatorSession::proof($user));
        $this->redirect($this->loginDestination());

        return null;
    }

    private function loginDestination(): string
    {
        $dashboard = Dashboard::getUrl(isAbsolute: false);
        $destination = parse_url((string) session()->pull('url.intended', ''));
        $path = $destination['path'] ?? '';
        if ($path !== $dashboard && ! str_starts_with($path, $dashboard.'/')) {
            return $dashboard;
        }

        if (rtrim(rawurldecode($path), '/') === AdminAccountResource::getUrl('index', isAbsolute: false)
            && ! AdminAccountResource::canViewAny()) {
            return $dashboard;
        }

        return isset($destination['query']) ? $path.'?'.$destination['query'] : $path;
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if (! $user instanceof User || ! parent::isUserAllowedToAccessPanel($user)) {
            return false;
        }

        $ipAccess = app(AdminIpAccess::class);
        if ($ipAccess->allows($user, request())) {
            return true;
        }

        $ip = $ipAccess->clientIp(request()) ?? '未识别';
        $this->ipDenialMessage = "IP：{$ip} 不在许可名单内";

        return false;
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
        throw ValidationException::withMessages([
            'data.username' => $this->ipDenialMessage ?? '账号或密码错误。',
        ]);
    }
}
