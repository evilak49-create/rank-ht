<?php

namespace Tests\Feature;

use App\Filament\Resources\MemberResource\Pages\ViewMember;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_password_guards_every_member_spending_route(): void
    {
        $member = Member::create(['phone' => '11912345678', 'password' => 'login-password']);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);

        $routes = ['cash-wallet/withdrawals', 'pix-withdrawals', 'shop/orders', 'platform-funds/orders'];
        foreach ($routes as $route) {
            $this->postJson('/api/v1/'.$route)->assertUnprocessable()->assertJsonPath('code', 'payment_password_not_set');
        }

        $this->putJson('/api/v1/payment-password', ['payment_password' => '012345', 'payment_password_confirmation' => '010101'])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_password');
        $this->assertNull($member->refresh()->payment_password);
        $this->putJson('/api/v1/payment-password', ['payment_password' => '012345', 'payment_password_confirmation' => '012345'])
            ->assertNoContent();
        $this->getJson('/api/v1/payment-password')->assertOk()->assertJsonPath('data.is_set', true);
        $this->assertTrue(Hash::check('012345', $member->refresh()->payment_password));
        $this->assertArrayNotHasKey('payment_password', $member->toArray());
        foreach ($routes as $route) {
            $this->postJson('/api/v1/'.$route, ['payment_password' => '123456'])
                ->assertUnprocessable()->assertJsonPath('code', 'payment_password_invalid');
            $this->postJson('/api/v1/'.$route, ['payment_password' => '012345'])
                ->assertUnprocessable()->assertJsonValidationErrors('request_id');
        }
    }

    public function test_wrong_password_attempts_share_a_limit_across_transaction_routes(): void
    {
        $member = Member::create(['phone' => '11912345678', 'password' => 'login-password']);
        $this->actingAsPaymentMember($member)->withSession(['member_session_version' => 0]);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/pix-withdrawals', ['payment_password' => '999999'])
                ->assertUnprocessable()->assertJsonPath('code', 'payment_password_invalid');
        }
        $this->postPaymentJson('/api/v1/platform-funds/orders', [])->assertTooManyRequests()->assertJsonPath('code', 'payment_password_locked');
        $this->travel(5)->minutes();
        $this->postPaymentJson('/api/v1/platform-funds/orders', [])->assertJsonValidationErrors('request_id');
    }

    public function test_member_can_change_password_and_authorized_admin_can_reset_it(): void
    {
        $member = Member::create(['phone' => '11912345678', 'password' => 'login-password']);
        $this->actingAsPaymentMember($member)->withSession(['member_session_version' => 0]);
        $data = ['password' => 'login-password', 'payment_password' => '234567', 'payment_password_confirmation' => '234567'];
        $this->putJson('/api/v1/payment-password', ['payment_password' => '234567', 'payment_password_confirmation' => '234567'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/v1/payment-password', $data)->assertJsonValidationErrors('current_payment_password');
        $this->putJson('/api/v1/payment-password', $data + ['current_payment_password' => '012345'])->assertNoContent();
        $this->assertTrue(Hash::check('234567', $member->refresh()->payment_password));

        $operator = User::factory()->create(['panel_enabled' => true]);
        $role = AdminRole::create(['name' => '会员运营', 'permissions' => ['members.view']]);
        $operator->roles()->attach($role);
        $this->actingAs($operator, 'web');
        Livewire::test(ViewMember::class, ['record' => $member->id])->assertActionHidden('reset_payment_password');
        $role->update(['permissions' => ['members.view', 'members.reset-password']]);
        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('reset_payment_password', ['payment_password' => '345678', 'payment_password_confirmation' => '345678'])
            ->assertHasNoActionErrors();
        $this->assertTrue(Hash::check('345678', $member->refresh()->payment_password));
        $this->assertDatabaseHas('admin_audits', [
            'member_id' => $member->id, 'user_id' => $operator->id, 'action' => 'member.payment_password_reset', 'details' => null,
        ]);
    }
}
