<?php

namespace Tests\Feature;

use App\Activities\CheckinRules;
use App\Filament\Resources\BusinessTimezoneResource\Pages\ListBusinessTimezones;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class MemberCheckinTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_in_requires_a_successful_deposit_today_and_refreshes_when_missing(): void
    {
        $this->travelTo(now()->utc()->setDate(2026, 11, 28)->setTime(4, 0));
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '签到运营', 'permissions' => ['activities.manage-checkin']]));
        app(CheckinRules::class)->save([['days' => 1, 'reward_cents' => 5]], $operator);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $this->postJson('/api/v1/check-in')->assertConflict();
        $this->assertDatabaseEmpty('member_checkins');

        $binding = $this->binding($member);
        $this->saveDeposit($binding, now()->utc()->subHours(2));
        $row = ['id' => 5000000001, 'userId' => 4000000001, 'amountChange' => 10000, 'tenantId' => 17, 'regionId' => 1,
            'changeType' => 'recharge', 'createTime' => '2026-11-28T03:15:00.000Z', 'currency' => 'BRL'];
        Http::preventStrayRequests();
        Http::fake(['https://partner.example.test/api/backend/trpc/assetsChange.list*' => Http::sequence()
            ->push(['result' => ['data' => ['json' => ['total' => 0, 'pageData' => []]]]])
            ->pushStatus(503)
            ->push(['result' => ['data' => ['json' => ['total' => 1, 'pageData' => [$row]]]]])]);
        $this->postJson('/api/v1/check-in')->assertConflict()->assertJsonPath('message', '今日暂无成功充值，完成充值后即可签到。');
        $this->postJson('/api/v1/check-in')->assertServiceUnavailable();
        $this->assertDatabaseEmpty('cash_balance_entries');
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.reward_cents', 5);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.reward_cents', 5);
        $this->assertDatabaseHas('platform_recharges', ['platform_binding_id' => $binding->id, 'external_id' => '5000000001']);
        $this->assertDatabaseCount('cash_balance_entries', 1);
        Http::assertSentCount(3);
    }

    public function test_sign_in_keeps_a_rounds_rule_version_and_never_rewards_the_same_day_twice(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '活动运营', 'permissions' => ['activities.manage-checkin']]));
        $rules = app(CheckinRules::class);
        $original = $rules->save([['days' => 2, 'reward_cents' => 5]], $operator);

        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $this->travelTo(now()->setDate(2026, 10, 1)->setTime(18, 0));
        $binding = $this->binding($member);
        $this->saveDeposit($binding, now());
        $this->getJson('/api/v1/check-in')->assertOk()
            ->assertJsonPath('data.tiers', [['days' => 2, 'reward_cents' => 5]]);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.rule_version', $original->id)
            ->assertJsonPath('data.streak', 1)->assertJsonPath('data.reward_cents', 0);

        $updated = $rules->save([['days' => 1, 'reward_cents' => 9]], $operator);
        $this->travel(1)->day();
        $this->saveDeposit($binding, now());
        $this->getJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.rule_version', $original->id)
            ->assertJsonPath('data.tiers', [['days' => 2, 'reward_cents' => 5]]);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.reward_cents', 5);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.reward_cents', 5);
        $this->assertSame(5, $member->refresh()->available_balance_cents);

        $this->travel(1)->day();
        $this->saveDeposit($binding, now());
        $this->getJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.rule_version', $updated->id)
            ->assertJsonPath('data.tiers', [['days' => 1, 'reward_cents' => 9]]);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.rule_version', $updated->id)
            ->assertJsonPath('data.streak', 1)->assertJsonPath('data.reward_cents', 9);
        $this->assertSame(14, $member->refresh()->available_balance_cents);
        $this->assertDatabaseCount('cash_balance_entries', 2);
    }

    public function test_check_in_returns_all_reward_tiers_in_day_order(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '活动运营', 'permissions' => ['activities.manage-checkin']]));
        $tiers = [['days' => 2, 'reward_cents' => 5], ['days' => 7, 'reward_cents' => 25], ['days' => 15, 'reward_cents' => 100]];
        app(CheckinRules::class)->save(array_reverse($tiers), $operator);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $this->saveDeposit($this->binding($member), now());
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);

        $this->getJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.tiers', $tiers);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.tiers', $tiers);
    }

    public function test_a_timezone_change_waits_for_the_old_midnight_and_does_not_duplicate_a_day(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '时区运营', 'permissions' => [
            'activities.manage-checkin', 'activities.view-checkin', 'system.manage-business-timezone',
        ]]));
        app(CheckinRules::class)->save([['days' => 1, 'reward_cents' => 5]], $operator);
        $this->travelTo(now()->setDate(2026, 10, 1)->setTime(23, 30));
        $this->actingAs($operator, 'web')->get('/admin/business-timezones')->assertOk();
        Livewire::test(ListBusinessTimezones::class)->callAction('schedule_timezone', [
            'timezone' => 'America/Los_Angeles',
        ])->assertHasNoActionErrors();
        $this->get('/admin/member-checkins')->assertOk();
        $this->assertDatabaseHas('business_timezones', [
            'timezone' => 'America/Los_Angeles', 'effective_at' => '2026-10-02 03:00:00',
        ]);

        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $binding = $this->binding($member);
        $this->saveDeposit($binding, now());
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.timezone', 'America/Sao_Paulo');
        $this->travel(4)->hours();
        $this->getJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.business_date', '2026-10-01');
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.timezone', 'America/Sao_Paulo');
        $this->assertSame(5, $member->refresh()->available_balance_cents);

        $this->travel(4)->hours();
        $this->saveDeposit($binding, now());
        $this->postJson('/api/v1/check-in')->assertOk()->assertJsonPath('data.timezone', 'America/Los_Angeles');
        $this->assertSame(10, $member->refresh()->available_balance_cents);
    }

    private function binding(Member $member): PlatformBinding
    {
        config(['services.platform_query.allowed_hosts' => ['partner.example.test']]);
        $platform = Platform::create(['name' => 'Check-in platform', 'promotion_url' => 'https://example.test', 'rating' => 5]);
        $platform->forceFill(['active_query_revision' => 1, 'active_query' => [
            'endpoint' => 'https://partner.example.test/api/backend/trpc/user.list',
            'admin_host' => 'admin.example.test', 'token' => 'fixture', 'account' => 'fixture',
            'fingerprint' => 'fixture', 'region_id' => 1, 'tenant_id' => 17,
        ]])->save();

        return PlatformBinding::create([
            'member_id' => $member->id, 'platform_id' => $platform->id,
            'platform_account_id' => '4000000001', 'query_phone' => $member->phone,
            'baseline_deposit_cents' => 0, 'baseline_valid_bet_cents' => 0, 'baseline_observed_at' => now(),
        ]);
    }

    private function saveDeposit(PlatformBinding $binding, \Carbon\CarbonInterface $at): void
    {
        DB::table('platform_recharges')->insert([
            'platform_binding_id' => $binding->id, 'network' => 'panda', 'external_id' => 'test-'.$at->timestamp,
            'amount_cents' => 100, 'recharged_at' => $at->copy()->utc(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
