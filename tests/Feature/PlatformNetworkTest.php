<?php

namespace Tests\Feature;

use App\Filament\Pages\RebateConfiguration;
use App\Filament\Resources\PlatformResource\Pages\ListPlatforms;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\Platform;
use App\Models\PointRule;
use App\Models\User;
use App\Platforms\PlatformAdministration;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PlatformNetworkTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_featured_position_is_reported_before_leaving_platform_details(): void
    {
        $operator = $this->operator(['platforms.view', 'platforms.edit', 'platforms.configure-query']);
        $this->actingAs($operator, 'web');
        app(PlatformAdministration::class)->create([
            'name' => 'Featured Platform', 'promotion_url' => 'https://example.test/featured', 'featured_position' => 2,
        ], $operator);

        Livewire::test(ListPlatforms::class)->mountAction('create_platform')
            ->goToWizardStep(2)
            ->set('mountedActions.0.data.name', 'New Platform')
            ->set('mountedActions.0.data.promotion_url', 'https://example.test/new')
            ->set('mountedActions.0.data.featured_position', 2)
            ->goToWizardStep(3)
            ->assertHasActionErrors(['featured_position' => 'unique'])
            ->assertNotified('首页精选位置不可用');

        $this->assertDatabaseCount('platforms', 1);
    }

    public function test_create_platform_defaults_to_panda_and_requires_its_query_configuration(): void
    {
        config([
            'services.platform_query.allowed_hosts' => ['partner.example.test'],
            'services.platform_query.defaults.token' => 'panda-test-default',
        ]);
        $operator = $this->operator(['platforms.view', 'platforms.edit', 'platforms.configure-query']);
        $this->actingAs($operator, 'web');
        $profile = ['name' => 'Network Platform', 'promotion_url' => 'https://example.test/register', 'rating' => '4.8'];
        Livewire::test(ListPlatforms::class)->mountAction('create_platform')
            ->assertActionDataSet(['network' => 'panda', 'rating' => 5])
            ->assertActionDataSet(['endpoint' => config('services.platform_query.defaults.endpoint'), 'token' => 'panda-test-default'])
            ->assertDontSee('同时保存接口草稿')
            ->set('mountedActions.0.data.network', 'wg')
            ->assertActionDataSet(['endpoint' => null, 'token' => null]);
        Livewire::test(ListPlatforms::class)->callAction('create_platform', $profile + ['token' => null])
            ->assertHasActionErrors(['token']);
        $this->assertDatabaseEmpty('platforms');
        Livewire::test(ListPlatforms::class)->callAction('create_platform', $profile + ['network' => 'unregistered'])
            ->assertHasActionErrors(['network']);
        $draft = $profile + [
            'network' => 'panda',
            'guarantee_amount_brl' => '1000000.50',
            'minimum_deposit_brl' => '10.50', 'minimum_withdrawal_brl' => '20.00',
            'virtual_max_wager_multiplier' => '25', 'virtual_max_rebate_percent' => '10.125',
            'withdrawal_time' => '5–30 min', 'support_url' => 'https://support.example.test/chat',
            'endpoint' => 'https://partner.example.test/api/backend/trpc/user.list',
            'admin_host' => 'admin.example.test', 'token' => 'test-only-token', 'account' => 'fixture',
            'fingerprint' => 'test-fingerprint', 'tenant_id' => 123, 'region_id' => 1,
            'client_language' => 'zh-CN', 'test_phone' => '推广 Test+_@01',
        ];
        Livewire::test(ListPlatforms::class)->callAction('create_platform', [
            ...$draft, 'endpoint' => 'https://denied.example.test/api/backend/trpc/user.list',
        ])->assertHasActionErrors(['endpoint']);
        $this->assertDatabaseEmpty('platforms');
        Livewire::test(ListPlatforms::class)->callAction('create_platform', $draft)
            ->assertHasNoActionErrors()->assertNotified('平台已保存');

        $platform = Platform::query()->sole();
        $this->assertDatabaseHas('platforms', ['id' => $platform->id, 'network' => 'panda', 'query_revision' => 1, 'active_query_revision' => null]);
        $this->assertSame('test-only-token', $platform->draft_query['token']);
        $this->assertSame('推广 Test+_@01', $platform->draft_query['test_phone']);
        $this->assertStringNotContainsString('test-only-token', DB::table('platforms')->sole()->draft_query);
        $this->getJson('/api/v1/platforms')->assertOk()->assertJsonCount(0, 'data');

        $platform->forceFill(['active_query_revision' => 1])->save();
        $this->getJson('/api/v1/platforms/'.$platform->id)->assertOk()
            ->assertJsonPath('data.guarantee_amount_brl', '1000000.50')
            ->assertJsonPath('data.minimum_deposit_brl', '10.50')
            ->assertJsonPath('data.minimum_withdrawal_brl', '20.00')
            ->assertJsonPath('data.withdrawal_time', '5–30 min')
            ->assertJsonPath('data.support_url', 'https://support.example.test/chat');

        $edit = TestAction::make('edit_profile')->table($platform);
        Livewire::test(ListPlatforms::class)->mountAction($edit)
            ->assertActionDataSet([
                'guarantee_amount_brl' => '1000000.50',
                'virtual_max_wager_multiplier' => '25.000000', 'virtual_max_rebate_percent' => '10.125000',
            ]);
        Livewire::test(ListPlatforms::class)->callAction($edit, ['support_url' => 'http://support.example.test/chat'])
            ->assertHasActionErrors(['support_url']);
        Livewire::test(ListPlatforms::class)->callAction($edit, ['minimum_withdrawal_brl' => '25.75', 'withdrawal_time' => null])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/platforms/'.$platform->id)->assertOk()
            ->assertJsonPath('data.minimum_withdrawal_brl', '25.75')
            ->assertJsonPath('data.withdrawal_time', null);
        Livewire::test(ListPlatforms::class)->callAction($edit, ['guarantee_amount_brl' => null])
            ->assertHasNoActionErrors();
        $this->getJson('/api/v1/platforms')->assertOk()
            ->assertJsonPath('data.0.guarantee_amount_brl', null);

        $platform->forceFill(['featured_position' => 2])->save();
        Livewire::test(ListPlatforms::class)->callAction('create_platform', [
            ...$draft, 'name' => 'Second Platform', 'featured_position' => 2,
        ])->assertHasActionErrors(['featured_position' => 'unique'])
            ->assertNotified('首页精选位置不可用');
        $this->assertDatabaseCount('platforms', 1);
    }

    public function test_virtual_tier_migration_preserves_existing_platform_displays(): void
    {
        $migration = require database_path('migrations/2026_12_05_000002_move_virtual_rebate_tiers_to_platforms.php');
        $migration->down();
        PointRule::query()->latest('id')->firstOrFail()->forceFill([
            'virtual_max_wager_multiplier_micros' => 25_000_000,
            'virtual_max_rebate_percent_micros' => 12_500_000,
        ])->save();
        $platform = Platform::create(['name' => 'Existing', 'promotion_url' => 'https://example.test/existing', 'rating' => 5]);

        $migration->up();
        $this->assertSame(25_000_000, $platform->refresh()->virtual_max_wager_multiplier_micros);
        $this->assertSame(12_500_000, $platform->virtual_max_rebate_percent_micros);
        $this->assertNull(Platform::create([
            'name' => 'New', 'promotion_url' => 'https://example.test/new', 'rating' => 5,
        ])->virtual_max_wager_multiplier_micros);

        $platform->forceFill(['virtual_max_rebate_percent_micros' => null])->save();
        $this->actingAs($this->operator(['platforms.view', 'platforms.edit']), 'web');
        $edit = TestAction::make('edit_profile')->table($platform);
        Livewire::test(ListPlatforms::class)->callAction($edit, ['name' => 'Updated'])->assertHasNoActionErrors();
        $this->assertSame(25_000_000, $platform->refresh()->virtual_max_wager_multiplier_micros);
        $this->assertNull($platform->virtual_max_rebate_percent_micros);
        Livewire::test(ListPlatforms::class)->callAction($edit, ['virtual_max_wager_multiplier' => '26'])
            ->assertHasActionErrors(['virtual_max_rebate_percent']);
    }

    public function test_virtual_tiers_are_platform_specific_and_actual_tiers_are_shared(): void
    {
        $operator = $this->operator(['platforms.view', 'platforms.edit', 'points.manage-rules']);
        $first = app(PlatformAdministration::class)->create([
            'name' => 'First', 'promotion_url' => 'https://example.test/first',
        ], $operator);
        $second = app(PlatformAdministration::class)->create([
            'name' => 'Second', 'promotion_url' => 'https://example.test/second',
        ], $operator);
        $first->forceFill(['active_query_revision' => 1, 'featured_position' => 1])->save();
        $second->forceFill(['active_query_revision' => 1])->save();
        DB::table('platforms')->where('id', $second->id)->update([
            'rebate_tiers' => json_encode([['multiplier_micros' => 1000000, 'percent_micros' => 9000000]]),
        ]);
        PointRule::query()->latest('id')->firstOrFail()->forceFill([
            'rebate_percent_micros' => 500000, 'rebate_wager_multiplier_micros' => 1500000,
        ])->save();

        $this->actingAs($operator, 'web');
        $this->get('/admin/point-rules')->assertNotFound();
        $this->get('/admin/rebate-configuration')->assertOk()->assertSee('返利配置');
        $this->getJson('/api/v1/platforms/'.$second->id)->assertOk()
            ->assertJsonPath('data.max_rebate_percent', '0.500000')
            ->assertJsonPath('data.estimated_rebate_percent', '0.500000');

        $this->get('/admin/rebate-configuration')->assertDontSee('虚拟档位');
        $firstEdit = TestAction::make('edit_profile')->table($first);
        Livewire::test(ListPlatforms::class)->callAction($firstEdit, ['virtual_max_wager_multiplier' => '100'])
            ->assertHasActionErrors(['virtual_max_rebate_percent']);
        Livewire::test(ListPlatforms::class)->callAction($firstEdit, [
            'virtual_max_wager_multiplier' => '100', 'virtual_max_rebate_percent' => '60.5',
        ])->assertHasNoActionErrors();
        $secondEdit = TestAction::make('edit_profile')->table($second);
        Livewire::test(ListPlatforms::class)->callAction($secondEdit, [
            'virtual_max_wager_multiplier' => '25', 'virtual_max_rebate_percent' => '12.5',
        ])->assertHasNoActionErrors();
        Livewire::test(RebateConfiguration::class)->set('data.tiers', [
            ['wager_multiplier' => '4', 'rebate_percent' => '3'],
            ['wager_multiplier' => '2', 'rebate_percent' => '1'],
        ])->call('save')->assertHasNoErrors();
        Livewire::test(RebateConfiguration::class)->set('data.tiers', [
            ['wager_multiplier' => '2.0', 'rebate_percent' => '1'],
            ['wager_multiplier' => '2.00', 'rebate_percent' => '3'],
        ])->call('save')->assertHasErrors(['data.tiers']);

        foreach ([$first->id => '60.500000', $second->id => '12.500000'] as $id => $estimatedPercent) {
            $this->getJson('/api/v1/platforms/'.$id)->assertOk()
                ->assertJsonPath('data.min_rebate_wager_multiplier', '2.000000')
                ->assertJsonPath('data.max_rebate_percent', '3.000000')
                ->assertJsonPath('data.estimated_rebate_percent', $estimatedPercent)
                ->assertJsonPath('data.rebate_tiers.1.wager_multiplier', '4.000000');
        }
        foreach (['/api/v1/platforms', '/api/v1/platforms/featured'] as $path) {
            $this->getJson($path)->assertOk()
                ->assertJsonPath('data.0.id', $first->id)
                ->assertJsonPath('data.0.max_rebate_percent', '3.000000')
                ->assertJsonPath('data.0.estimated_rebate_percent', '60.500000');
        }
        $this->getJson('/api/v1/platforms')->assertJsonPath('data.1.estimated_rebate_percent', '12.500000');

        $member = Member::create(['phone' => '11912345678', 'password' => 'test-password']);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $this->putJson('/api/v1/platform-favorites/'.$second->id)->assertNoContent();
        $this->getJson('/api/v1/platform-favorites')->assertOk()
            ->assertJsonPath('data.0.estimated_rebate_percent', '12.500000');
        $this->getJson('/api/v1/platforms/bindable')->assertOk()
            ->assertJsonPath('data.0.estimated_rebate_percent', '60.500000')
            ->assertJsonPath('data.1.estimated_rebate_percent', '12.500000');
        $this->actingAs($operator, 'web');

        Livewire::test(ListPlatforms::class)->callAction($secondEdit, [
            'virtual_max_wager_multiplier' => null, 'virtual_max_rebate_percent' => null,
        ])->assertHasNoActionErrors();
        $this->getJson('/api/v1/platforms/'.$second->id)->assertJsonPath('data.estimated_rebate_percent', '3.000000');

        Livewire::test(RebateConfiguration::class)->set('data.tiers', [])->call('save')->assertHasNoErrors();
        $this->getJson('/api/v1/platforms/featured')->assertOk()->assertJsonPath('data.0.estimated_rebate_percent', null);
        $this->getJson('/api/v1/platforms/'.$second->id)->assertOk()
            ->assertJsonPath('data.min_rebate_wager_multiplier', null)
            ->assertJsonPath('data.max_rebate_percent', null)
            ->assertJsonStructure(['data' => ['estimated_rebate_percent']])
            ->assertJsonPath('data.estimated_rebate_percent', null)
            ->assertJsonPath('data.rebate_tiers', []);
    }

    public function test_public_platform_rule_reflects_the_latest_points_and_rebate_configuration(): void
    {
        $platform = app(PlatformAdministration::class)->create([
            'name' => 'Rules Platform', 'promotion_url' => 'https://example.test/register',
        ], $this->operator(['platforms.edit']));
        $this->assertSame('5.0', $platform->rating);
        $url = '/api/v1/platforms/'.$platform->id.'/point-rule';
        $this->getJson($url)->assertNotFound();
        $platform->forceFill(['active_query_revision' => 1])->save();

        PointRule::create([
            'points_per_brl_micros' => 12500, 'wager_multiplier_micros' => 2250000,
            'rebate_percent_micros' => 3250000, 'rebate_wager_multiplier_micros' => 4500000,
        ]);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => [
            'points_per_brl' => '0.012500', 'wager_multiplier' => '2.250000',
            'rebate_percent' => '3.250000', 'rebate_wager_multiplier' => '4.500000',
        ]]);

        PointRule::create([
            'points_per_brl_micros' => 25000, 'wager_multiplier_micros' => 1000000,
            'rebate_percent_micros' => 0, 'rebate_wager_multiplier_micros' => 5000000,
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.points_per_brl', '0.025000')
            ->assertJsonPath('data.rebate_percent', '0.000000')->assertJsonPath('data.rebate_wager_multiplier', null);
    }

    public function test_profile_editor_cannot_change_a_platform_network_or_save_credentials_without_permission(): void
    {
        $operator = $this->operator(['platforms.view', 'platforms.edit']);
        $this->actingAs($operator, 'web');
        Livewire::test(ListPlatforms::class)->assertActionHidden('create_platform');
        $service = app(PlatformAdministration::class);
        $profile = ['name' => 'Existing Platform', 'promotion_url' => 'https://example.test/register', 'rating' => '4.8'];
        $platform = $service->create($profile, $operator);
        $service->update($platform, [...$profile, 'network' => 'unregistered'], $operator);
        $this->assertDatabaseHas('platforms', ['id' => $platform->id, 'network' => 'panda', 'query_revision' => 0]);

        try {
            $service->create($profile, $operator, ['token' => 'test-only-token']);
            $this->fail('Saving a query draft requires the query configuration permission.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertDatabaseCount('platforms', 1);
    }

    private function operator(array $permissions): User
    {
        $user = User::factory()->create();
        $user->forceFill(['panel_enabled' => true])->save();
        $user->roles()->attach(AdminRole::create(['name' => '平台运营测试', 'permissions' => $permissions]));

        return $user;
    }
}
