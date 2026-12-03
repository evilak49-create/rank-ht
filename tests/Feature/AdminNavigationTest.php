<?php

namespace Tests\Feature;

use App\Auth\AdminPermissions;
use App\Filament\Resources\CashBalanceEntryResource\Pages\ListCashBalanceEntries;
use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\PlatformResource\Pages\ListPlatforms;
use App\Filament\Resources\RebateRecordResource\Pages\ListRecords as ListRebateRecords;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\PointQuote;
use App\Models\PointRule;
use App\Models\RebateRecord;
use App\Models\RescueFundClaim;
use App\Models\RescuePacket;
use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sidebar_groups_related_features_together(): void
    {
        $this->signInWith(array_keys(AdminPermissions::LABELS));

        $this->get('/admin')->assertOk();

        $groups = $this->groupedItems();
        $this->assertSame(['会员管理', '推广管理', '平台管理', '域名管理', '资金管理', '活动管理', '内容管理', '客服管理', '系统管理'], array_keys($groups));
        $this->assertContains('渠道管理', $groups['推广管理']);
        $this->assertSame(['域名列表'], $groups['域名管理']);
        $this->assertContains('返利管理', $groups['平台管理']);
        $this->assertContains('救援红包', $groups['平台管理']);
        $this->get('/admin/rescue-packets')->assertOk()->assertDontSee('历史救援金');
        $this->assertContains('出款管理', $groups['资金管理']);
        $this->assertContains('三方渠道', $groups['资金管理']);
        $this->assertContains('返利记录', $groups['资金管理']);
        $this->assertContains('对话列表', $groups['客服管理']);
        foreach (['返利配置', '救援配置', '商品管理', '商品订单', '积分流水', '保障资格'] as $entry) {
            $this->assertNotContains($entry, array_merge(...array_values($groups)));
        }

        $this->get('/admin/cashback-settlements')->assertOk()->assertSee('返利配置');
        $this->get('/admin/rescue-fund-claims')->assertOk()->assertSee('救援配置');
        $this->get('/admin/products')->assertNotFound();
        $this->get('/admin/shop-orders')->assertNotFound();
    }

    public function test_consolidated_sidebar_only_lists_authorized_entries(): void
    {
        $this->signInWith(['content.manage']);

        $this->get('/admin')->assertOk();

        $this->assertSame(['内容管理' => ['Banner', '公告管理', '帮助中心']], $this->groupedItems());
        $this->get('/admin/support-settings')->assertForbidden();
        $this->get('/admin/rescue-fund-configuration')->assertForbidden();
        $this->get('/admin/cash-balance-entries')->assertForbidden();
        $this->get('/admin/rebate-records')->assertForbidden();
    }

    public function test_operator_can_find_and_filter_cash_entries(): void
    {
        $this->signInWith(['points.view', 'funds.view', 'pix.view']);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        foreach (['rescue_fund' => 1_500, 'rebate' => 2_500] as $source => $amount) {
            DB::table('cash_balance_entries')->insert([
                'member_id' => $member->id, 'source' => $source, 'source_id' => 73,
                'amount_cents' => $amount, 'balance_after_cents' => $amount, 'created_at' => now(),
            ]);
        }

        $this->get('/admin/cash-balance-entries')->assertOk();
        Livewire::test(ListCashBalanceEntries::class)->searchTable($member->phone)
            ->filterTable('source', 'rescue_fund')->assertSee('R$ 15.00')->assertDontSee('R$ 25.00');
    }

    public function test_admin_displays_and_filters_timestamps_using_brasilia_days_by_default(): void
    {
        $this->signInWith(['points.view', 'funds.view', 'pix.view']);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        DB::table('cash_balance_entries')->insert([
            ['member_id' => $member->id, 'source' => 'rebate', 'source_id' => 41, 'amount_cents' => 1500,
                'balance_after_cents' => 1500, 'created_at' => '2026-12-02 02:30:00'],
            ['member_id' => $member->id, 'source' => 'rebate', 'source_id' => 42, 'amount_cents' => 2500,
                'balance_after_cents' => 4000, 'created_at' => '2026-12-02 03:30:00'],
        ]);

        $this->get('/admin/cash-balance-entries')->assertOk()->assertSee('2026-12-01 23:30:00')->assertSee('2026-12-02 00:30:00');
        Livewire::test(ListCashBalanceEntries::class)->filterTable('created_at', ['from' => '2026-12-01', 'until' => '2026-12-01'])
            ->assertSee('R$ 15.00')->assertDontSee('R$ 25.00');
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_configuration_permission_alone_does_not_expose_financial_records(): void
    {
        $this->signInWith(['points.manage-rules']);
        $this->get('/admin/rebate-configuration')->assertOk();
        $this->get('/admin/cashback-settlements')->assertForbidden();
        $this->get('/admin/rescue-fund-claims')->assertForbidden();
    }

    public function test_rebate_records_show_completed_settlements_and_dispatched_packets_in_the_selected_time_window(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(12, 0));
        $this->signInWith(['points.view']);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $platform = Platform::create(['name' => 'History Platform', 'promotion_url' => 'https://example.test', 'rating' => 5]);
        $binding = PlatformBinding::create(['member_id' => $member->id, 'platform_id' => $platform->id,
            'platform_account_id' => 'fixture', 'query_phone' => $member->phone, 'baseline_deposit_cents' => 0,
            'baseline_valid_bet_cents' => 0, 'baseline_observed_at' => now()->subDays(2)]);
        $keys = ['member_id' => $member->id, 'platform_id' => $platform->id, 'platform_binding_id' => $binding->id];
        $start = ['observed_at' => '2026-11-27T12:00:00Z', 'valid_bet_cents' => 1000];
        $end = ['observed_at' => '2026-11-28T12:00:00Z', 'valid_bet_cents' => 42100];
        $quote = PointQuote::create($keys + ['point_rule_id' => PointRule::query()->value('id'), 'baseline_version' => 1,
            'estimated_points' => 0, 'rebate_cents' => 151, 'eligibility' => 'eligible', 'expires_at' => now(),
            'snapshot' => ['baseline_observed_at' => $start['observed_at'], 'observed_at' => $end['observed_at'],
                'deposit_cents' => 15100, 'valid_bet_cents' => 30800, 'rebate_percent' => '1.000000', 'net_loss_cents' => '123']]);
        $quote->forceFill(['confirmed_at' => now()->subDay()])->save();
        $unconfirmed = $quote->replicate(['confirmed_at']);
        $unconfirmed->save();
        $platformSnapshot = $keys + ['platform_name' => $platform->name];
        $claim = RescueFundClaim::create($platformSnapshot + ['amount_cents' => 320, 'credited_at' => now()->subDay()->subHour(),
            'request_id' => (string) Str::uuid(), 'calculation' => ['deposit_cents' => 16000, 'net_loss_cents' => 700, 'settings' => ['percent_micros' => 2000000],
                'period_start_snapshot' => $start, 'period_end_snapshot' => $end]]);
        $packet = RescuePacket::create($platformSnapshot + ['point_quote_id' => $quote->id, 'business_day' => '2026-11-28',
            'amount_cents' => 600, 'release_at' => now()->subDay()->addMinute(), 'calculation' => ['deposit_cents' => 16000, 'net_loss_cents' => '650',
                'start' => $start, 'end' => $end, 'actual_percent_micros' => 1000000, 'maximum_percent_micros' => 5000000]]);
        RescuePacket::create($platformSnapshot + ['point_quote_id' => $unconfirmed->id, 'business_day' => '2026-11-29',
            'amount_cents' => 999, 'release_at' => now()->addMinute(), 'calculation' => []]);

        $this->get('/admin/rebate-records')->assertOk()->assertSee('结算起始时间')->assertSee('期间打码量')
            ->assertSee('总返利')->assertSee('总红包')->assertSee('R$ 471.00')->assertSee('R$ 1130.00')
            ->assertSee('本期亏损')->assertSee('总亏损')->assertSee('亏损总额')->assertSee('R$ 14.73')
            ->assertSeeInOrder(['今天', '昨天', '最近 7 天', '最近 30 天', '返利统计']);
        $rows = RebateRecord::history()->orderByDesc('settled_at')->get();
        $this->assertSame(['RP-'.$packet->id, 'RB-'.$quote->id, 'RF-'.$claim->id], $rows->modelKeys());
        Livewire::test(ListRebateRecords::class)->searchTable($member->phone)
            ->call('useSettlementPreset', 'today')->assertCanNotSeeTableRecords($rows)
            ->call('useSettlementPreset', 'yesterday')->assertCanSeeTableRecords($rows)->assertSee('R$ 471.00')
            ->call('useSettlementPreset', 'week')->assertSet('rangeFrom', '2026-11-23T00:00:00')
            ->call('useSettlementPreset', 'month')->assertSet('rangeFrom', '2026-10-31T00:00:00')
            ->set('rangeFrom', '2026-11-28T09:00')->set('rangeUntil', '2026-11-28T09:01')->call('applySettlementRange')
            ->assertCanSeeTableRecords($rows->take(2))->assertCanNotSeeTableRecords($rows->slice(2))
            ->assertSee('R$ 311.00')->assertSee('R$ 719.00')->assertDontSee('R$ 471.00')
            ->assertSee('R$ 7.73')->assertDontSee('R$ 14.73')
            ->filterTable('source', 'rescue_packet')
            ->assertCanSeeTableRecords($rows->take(1))->assertCanNotSeeTableRecords($rows->slice(1))
            ->assertSee('R$ 160.00')->assertSee('R$ 411.00')->assertSee('4%')->assertSee('R$ 6.00');

        $snapshot = $quote->snapshot;
        unset($snapshot['net_loss_cents']);
        $quote->update(['snapshot' => $snapshot]);
        $this->assertSame('650', (string) RebateRecord::history()->findOrFail('RB-'.$quote->id)->period_loss);
        $snapshot['baseline_observed_at'] = '2026-11-27T13:00:00Z';
        $quote->update(['snapshot' => $snapshot]);
        $this->assertNull(RebateRecord::history()->findOrFail('RB-'.$quote->id)->period_loss);
    }

    public function test_platform_and_member_rows_each_render_one_named_action_menu(): void
    {
        $this->signInWith(array_keys(AdminPermissions::LABELS));
        Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        Platform::create(['name' => 'Menu Platform', 'promotion_url' => 'https://example.test', 'rating' => '4.8']);

        foreach ([ListPlatforms::class => 'configure_query', ListMembers::class => 'reset_password'] as $page => $entry) {
            $component = Livewire::test($page)->assertSee('操作');
            $actions = $component->instance()->getTable()->getRecordActions();
            $menus = array_values(array_filter($actions, fn ($action): bool => $action instanceof ActionGroup));
            $this->assertCount(1, $menus);
            $menu = $menus[0];
            $this->assertInstanceOf(ActionGroup::class, $menu);
            $this->assertSame('操作', $menu->getLabel());
            $this->assertArrayHasKey($entry, $menu->getFlatActions());
            if ($page === ListPlatforms::class) {
                $names = array_keys($menu->getFlatActions());
                $this->assertGreaterThan(array_search('disable', $names, true), array_search('delete', $names, true));
            }
        }
    }

    private function signInWith(array $permissions): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => 'Navigation operator', 'permissions' => $permissions]));
        $this->actingAs($operator, 'web');
    }

    private function groupedItems(): array
    {
        return collect(Filament::getNavigation())
            ->filter(fn (NavigationGroup $group): bool => filled($group->getLabel()))
            ->mapWithKeys(fn (NavigationGroup $group): array => [
                $group->getLabel() => collect($group->getItems())
                    ->map(fn (NavigationItem $item): string => $item->getLabel())->values()->all(),
            ])->all();
    }
}
