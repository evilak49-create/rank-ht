<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminLogin;
use App\Auth\AdminAppAuthentication;
use App\Auth\AdminAuthenticatorSession;
use App\Auth\AdminIpAccess;
use App\Models\AdminRole;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_sign_in_with_a_username_and_five_digit_password(): void
    {
        $this->artisan('admin:create', ['username' => 'operator'])
            ->expectsQuestion('后台密码（最少 5 个字符）', '12345')
            ->assertSuccessful();

        $this->get('/admin/login')->assertOk()->assertSee('账号')->assertDontSee('data.email');
        Livewire::test(AdminLogin::class)
            ->fillForm(['username' => 'OPERATOR', 'password' => '12345'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticated('web');
        $this->assertDatabaseHas('users', ['username' => 'operator', 'email' => null]);
        $setupPath = route('filament.admin.auth.multi-factor-authentication.set-up-required', absolute: false);
        $this->get('https://qvip.com/admin')->assertRedirect('https://qvip.com'.$setupPath);
        $this->get('https://qvip.com'.$setupPath)->assertOk();
        $provider = AdminAppAuthentication::make();
        $secret = $provider->generateSecret();
        $this->assertStringStartsWith('data:image/', $provider->generateQrCodeDataUri($secret));
        $provider->saveSecret(auth('web')->user(), $secret);
        $this->get('https://qvip.com'.$setupPath)->assertRedirect('https://qvip.com/admin');
        $this->get('https://qvip.com/admin')->assertOk();
    }

    public function test_an_enrolled_admin_needs_a_valid_totp_to_sign_in(): void
    {
        $staff = User::factory()->create(['username' => 'operator', 'password' => '12345']);
        $staff->forceFill(['panel_enabled' => true, 'admin_totp_required' => true])->save();
        $provider = AppAuthentication::make();
        $secret = $provider->generateSecret();
        $staff->saveAppAuthenticationSecret($secret);
        $this->assertNotSame($secret, $staff->getRawOriginal('admin_totp_secret'));
        $this->get('/admin/admin-accounts?tableSearch=operator')->assertRedirect('/admin/login');
        $login = Livewire::test(AdminLogin::class)->fillForm(['username' => 'operator', 'password' => '12345'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertGuest('web');
        $login->set('data.multiFactor.app.code', $provider->getCurrentCode($staff))
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect('/admin');
        $this->assertAuthenticatedAs($staff, 'web');
        $this->get('/admin/admin-accounts')->assertForbidden();
        $page = $this->get('/admin')->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $match));
        $payload = ['components' => [['snapshot' => html_entity_decode($match[1], ENT_QUOTES), 'updates' => [], 'calls' => []]]];
        $this->withSession([AdminAuthenticatorSession::KEY => null])
            ->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])
            ->assertRedirect('/admin/login');
    }

    public function test_an_account_manager_returns_to_the_requested_accounts_page(): void
    {
        $staff = User::factory()->create(['username' => 'manager', 'password' => '12345']);
        $staff->forceFill(['panel_enabled' => true])->save();
        $staff->roles()->attach(AdminRole::create(['name' => 'Accounts', 'permissions' => ['system.manage-admins']]));

        $requestedPage = '/admin/admin-accounts?tableSearch=manager';
        $this->get($requestedPage)->assertRedirect('/admin/login');
        $login = Livewire::test(AdminLogin::class)->fillForm(['username' => 'manager', 'password' => '12345'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect(url($requestedPage));
        $this->assertSame($requestedPage, $login->effects['redirect']);
        $this->get($requestedPage)->assertOk();
    }

    public function test_login_removes_the_host_from_a_previous_admin_destination(): void
    {
        $staff = User::factory()->create(['username' => 'operator', 'password' => '12345']);
        $staff->forceFill(['panel_enabled' => true])->save();
        $this->withSession(['url.intended' => 'https://rank.09vip.cc/admin/members?tableSearch=member']);

        $login = Livewire::test(AdminLogin::class)->fillForm(['username' => 'operator', 'password' => '12345'])
            ->call('authenticate')->assertHasNoFormErrors();

        $this->assertSame('/admin/members?tableSearch=member', $login->effects['redirect']);
    }

    public function test_login_reports_the_ip_used_for_allowlist_comparison(): void
    {
        $access = app(AdminIpAccess::class);
        $request = Request::create('/admin/login', server: [
            'REMOTE_ADDR' => '173.245.48.10', 'HTTP_CF_CONNECTING_IP' => '2001:db8::5',
        ]);
        $this->assertSame('2001:db8::5', $access->clientIp($request));

        $request->server->set('REMOTE_ADDR', '203.0.113.5');
        $this->assertSame('203.0.113.5', $access->clientIp($request));
    }

    public function test_ip_allowlist_is_specific_to_the_account_and_applies_to_existing_sessions(): void
    {
        $staff = User::factory()->create(['username' => 'restricted', 'password' => 'secret-password']);
        $staff->forceFill(['panel_enabled' => true, 'admin_allowed_ips' => ['198.51.100.0/24']])->save();
        Livewire::test(AdminLogin::class)->fillForm(['username' => 'restricted', 'password' => 'secret-password'])
            ->call('authenticate')->assertHasFormErrors(['username'])
            ->assertSee('IP：127.0.0.1 不在许可名单内')
            ->fillForm(['password' => 'incorrect-password'])
            ->call('authenticate')->assertHasFormErrors(['username'])
            ->assertSee('账号或密码错误。')->assertDontSee('不在许可名单内');
        $this->assertGuest('web');
        $this->get('/admin/login')->assertOk();

        $this->actingAs($staff, 'web');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->get('/admin', ['CF-Connecting-IP' => '198.51.100.5', 'X-Forwarded-For' => '198.51.100.5'])
            ->assertForbidden();
        $page = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.5'])->get('/admin')->assertOk();
        $this->assertSame(1, preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $match));
        $payload = ['components' => [['snapshot' => html_entity_decode($match[1], ENT_QUOTES), 'updates' => [], 'calls' => []]]];
        $this->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->postJson(EndpointResolver::updatePath(), $payload, ['X-Livewire' => 'true'])->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->get('/admin', ['CF-Connecting-IP' => '198.51.100.5'])->assertOk();
        $this->get('/admin', ['CF-Connecting-IP' => '203.0.113.5'])->assertForbidden();
        $this->get('/admin/protection-claims/1/evidence/1')->assertForbidden();
        $this->get('/up')->assertOk();
    }
}
