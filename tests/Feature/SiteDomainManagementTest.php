<?php

namespace Tests\Feature;

use App\Filament\Resources\PromotionChannelResource\Pages\CreatePromotionChannel;
use App\Filament\Resources\PromotionChannelResource\Pages\ListPromotionChannels;
use App\Filament\Resources\SiteDomainResource\Pages\CreateSiteDomain;
use App\Filament\Resources\SiteDomainResource\Pages\ListSiteDomains;
use App\Models\AdminRole;
use App\Models\PromotionChannel;
use App\Models\SiteDomain;
use App\Models\User;
use App\Pwa\PwaConfiguration;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SiteDomainManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_domain_permissions_and_creation_gate_the_channel_url_and_pwa_selection(): void
    {
        $admin = User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(AdminRole::create(['name' => 'Channel operator', 'permissions' => [
            'members.view', 'members.manage-promotion-channels', 'system.manage-pwa',
        ]]));
        $this->actingAs($admin, 'web')->get('/admin/domains')->assertForbidden();

        Livewire::test(CreatePromotionChannel::class)->fillForm(['name' => 'Needs a domain'])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
        $this->assertDatabaseCount('promotion_channels', 0);

        $admin->roles()->attach(AdminRole::create(['name' => 'Domain operator', 'permissions' => ['system.manage-domains']]));
        $this->get('/admin/domains')->assertOk();
        $this->get('/admin/domains/create')->assertOk();
        Livewire::test(CreateSiteDomain::class)->fillForm(['host' => 'PROMO.com.br', 'purpose' => 'channel'])
            ->call('create')->assertHasNoErrors();
        Livewire::test(CreateSiteDomain::class)->fillForm(['host' => 'www.promo.com.br', 'purpose' => 'channel'])
            ->call('create')->assertHasNoErrors();
        Livewire::test(CreateSiteDomain::class)->fillForm(['host' => 'install.example.test', 'purpose' => 'pwa'])
            ->call('create')->assertHasNoErrors();

        $domain = SiteDomain::where('host', 'promo.com.br')->sole();
        $subdomain = SiteDomain::where('host', 'www.promo.com.br')->sole();
        SiteDomain::create(['host' => 'com.br', 'purpose' => SiteDomain::CHANNEL]);
        $pwaDomain = SiteDomain::where('host', 'install.example.test')->sole();
        Livewire::test(CreatePromotionChannel::class)->fillForm(['name' => 'PWA is unavailable', 'site_domain_id' => $pwaDomain->id])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
        $create = Livewire::test(CreatePromotionChannel::class);
        $this->assertSame([$domain->id => $domain->host], $create->instance()->form->getComponent('site_domain_id')->getOptions());
        $create->fillForm(['name' => 'Subdomain', 'site_domain_id' => $subdomain->id])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
        Livewire::test(CreatePromotionChannel::class)->fillForm(['name' => 'Campaign', 'site_domain_id' => $domain->id])
            ->call('create')->assertHasNoErrors();
        $channel = PromotionChannel::query()->sole();
        $this->assertSame($domain->id, $channel->site_domain_id);
        $this->assertSame('https://promo.com.br', $channel->promotionUrl());
        Livewire::test(CreatePromotionChannel::class)->fillForm(['name' => 'Duplicate', 'site_domain_id' => $domain->id])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
        $this->get('/go/'.$channel->code)->assertRedirect('/');

        $pwa = app(PwaConfiguration::class);
        $pwa->save(array_replace($pwa->read(), ['host' => 'install.example.test']));
        $this->assertSame('install.example.test', $pwa->read()['host']);
        $this->assertNotContains('promo.com.br', $pwa->domains());
        $this->expectException(ValidationException::class);
        $pwa->save(array_replace($pwa->read(), ['host' => 'promo.com.br']));
    }

    public function test_a_root_binding_takes_priority_over_a_legacy_subdomain_binding(): void
    {
        $admin = User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(AdminRole::create(['name' => 'Channel operator', 'permissions' => [
            'members.view', 'members.manage-promotion-channels',
        ]]));
        $this->actingAs($admin, 'web');
        $root = SiteDomain::create(['host' => 'promo.com.br', 'purpose' => SiteDomain::CHANNEL]);
        $subdomain = SiteDomain::create(['host' => 'www.promo.com.br', 'purpose' => SiteDomain::CHANNEL]);
        $legacy = PromotionChannel::create(['name' => 'Legacy', 'promotion_host' => $subdomain->host]);
        $legacy->siteDomain()->associate($subdomain)->save();

        $create = Livewire::test(CreatePromotionChannel::class);
        $this->assertSame([], $create->instance()->form->getComponent('site_domain_id')->getOptions());
        $create->fillForm(['name' => 'Conflicting root', 'site_domain_id' => $root->id])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
        $request = \Illuminate\Http\Request::create('https://'.$subdomain->host.'/');
        $this->assertSame($legacy->id, app(\App\Promotion\PromotionAttribution::class)->channelId($request));

        $legacyRoot = PromotionChannel::create(['name' => 'Legacy root', 'promotion_host' => $root->host]);
        $legacyRoot->siteDomain()->associate($root)->save();
        $this->assertSame($legacyRoot->id, app(\App\Promotion\PromotionAttribution::class)->channelId($request));
        $this->get('https://'.$subdomain->host.'/go/'.$legacy->code)->assertRedirect('/');
        $this->get('https://'.$root->host.'/go/'.$legacy->code)->assertRedirect('/');
        $this->assertDatabaseHas('promotion_visits', ['promotion_channel_id' => $legacyRoot->id]);
        $this->assertDatabaseMissing('promotion_visits', ['promotion_channel_id' => $legacy->id]);
    }

    public function test_domain_list_edits_and_deletes_domains_with_existing_validation(): void
    {
        $admin = User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(AdminRole::create(['name' => 'Domain operator', 'permissions' => [SiteDomain::MANAGE]]));
        $this->actingAs($admin, 'web');

        SiteDomain::query()->where('purpose', SiteDomain::PWA)->delete();
        $domain = SiteDomain::create(['host' => 'install.example.test', 'purpose' => SiteDomain::PWA]);
        $other = SiteDomain::create(['host' => 'promo.example.test', 'purpose' => SiteDomain::CHANNEL]);
        $pwa = app(PwaConfiguration::class);
        $pwa->save(array_replace($pwa->read(), ['host' => $domain->host]));

        $edit = TestAction::make('edit')->table($domain);
        Livewire::test(ListSiteDomains::class)
            ->callAction($edit, ['host' => strtoupper($other->host), 'purpose' => SiteDomain::CHANNEL])
            ->assertHasActionErrors(['host' => ['unique']]);
        Livewire::test(ListSiteDomains::class)
            ->callAction($edit, ['host' => strtoupper($domain->host), 'purpose' => SiteDomain::PWA])
            ->assertHasNoActionErrors();
        $page = Livewire::test(ListSiteDomains::class)
            ->callAction($edit, ['host' => ' APP.example.test ', 'purpose' => SiteDomain::PWA])
            ->assertHasNoActionErrors();
        $this->assertSame('app.example.test', $domain->refresh()->host);
        $this->assertSame('app.example.test', $pwa->read()['host']);

        $delete = TestAction::make('delete')->table($domain);
        $page->mountAction($delete);
        $this->assertModelExists($domain);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertModelMissing($domain);
        $this->assertModelExists($other);
        $this->assertFalse($pwa->read()['enabled']);
    }

    public function test_removing_a_channel_domain_preserves_previously_issued_links(): void
    {
        $admin = User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(AdminRole::create(['name' => 'Domain operator', 'permissions' => [SiteDomain::MANAGE]]));
        $this->actingAs($admin, 'web');

        $domain = SiteDomain::create(['host' => 'promo.example.test', 'purpose' => SiteDomain::CHANNEL]);
        $channel = PromotionChannel::create(['name' => 'Campaign', 'promotion_host' => $domain->host]);
        $url = $channel->promotionUrl();

        Livewire::test(ListSiteDomains::class)->callAction(TestAction::make('delete')->table($domain))
            ->assertHasNoActionErrors();

        $this->assertModelMissing($domain);
        $this->assertSame($url, $channel->refresh()->promotionUrl());
        $this->get('/go/'.$channel->code)->assertRedirect('/');
    }

    public function test_binding_a_legacy_channel_reserves_the_domain_even_after_the_channel_is_deleted(): void
    {
        $admin = User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(AdminRole::create(['name' => 'Operator', 'permissions' => [
            'members.view', 'members.manage-promotion-channels', SiteDomain::MANAGE,
        ]]));
        $this->actingAs($admin, 'web');
        $domain = SiteDomain::create(['host' => 'promo.test', 'purpose' => 'channel']);
        $free = SiteDomain::create(['host' => 'free.test', 'purpose' => 'channel']);
        $channel = PromotionChannel::create(['name' => 'Legacy channel']);

        Livewire::test(ListPromotionChannels::class)->callAction(TestAction::make('edit')->table($channel), data: [
            'site_domain_id' => $domain->id,
        ])->assertHasNoActionErrors();
        $this->assertTrue($channel->refresh()->siteDomain->is($domain));
        $page = Livewire::test(CreatePromotionChannel::class);
        $this->assertSame([$free->id => $free->host], $page->instance()->form->getComponent('site_domain_id')->getOptions());

        Livewire::test(ListSiteDomains::class)
            ->assertActionHidden(TestAction::make('edit')->table($domain))
            ->assertActionHidden(TestAction::make('delete')->table($domain));
        $channel->delete();
        Livewire::test(CreatePromotionChannel::class)->fillForm(['name' => 'Duplicate', 'site_domain_id' => $domain->id])
            ->call('create')->assertHasFormErrors(['site_domain_id']);
    }

    public function test_migration_binds_only_unique_legacy_hosts(): void
    {
        $migration = require database_path('migrations/2026_12_06_000001_bind_promotion_channels_to_site_domains.php');
        $migration->down();
        $unique = SiteDomain::create(['host' => 'unique.example.test', 'purpose' => 'channel']);
        $shared = SiteDomain::create(['host' => 'shared.example.test', 'purpose' => 'channel']);
        $first = PromotionChannel::create(['name' => 'Unique', 'promotion_host' => $unique->host]);
        $second = PromotionChannel::create(['name' => 'Shared A', 'promotion_host' => $shared->host]);
        $third = PromotionChannel::create(['name' => 'Shared B', 'promotion_host' => $shared->host]);

        $migration->up();
        $this->assertSame($unique->id, $first->refresh()->site_domain_id);
        $this->assertNull($second->refresh()->site_domain_id);
        $this->assertNull($third->refresh()->site_domain_id);
        $this->assertFalse(SiteDomain::query()->availableForPromotion()->whereKey($shared->id)->exists());
        $this->assertFalse(SiteDomain::query()->availableForPromotion($second)->whereKey($shared->id)->exists());
        $this->get('/go/'.$second->code)->assertRedirect('/');
    }
}
