<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use SensitiveParameter;

#[Fillable(['name', 'username', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'admin_totp_secret', 'admin_allowed_ips'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'panel_enabled' => 'boolean',
            'admin_totp_required' => 'boolean',
            'admin_totp_secret' => 'encrypted',
            'admin_allowed_ips' => 'array',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->panel_enabled === true;
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->admin_totp_secret;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        abort_if($secret === null && $this->admin_totp_required, 403);
        $this->forceFill(['admin_totp_secret' => $secret])->save();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->username ?? $this->name;
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(AdminRole::class);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->panel_enabled === true
            && $this->roles()->whereJsonContains('permissions', $permission)->exists();
    }

    public function grantedPermissions(): array
    {
        return $this->roles()->get()->flatMap(fn (AdminRole $role): array => $role->permissions)->unique()->values()->all();
    }
}
