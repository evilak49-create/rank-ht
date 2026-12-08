<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\PointQuote;
use App\Models\PromotionChannel;
use App\Promotion\PromotionTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PromotionChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_promotion_migration_can_resume_when_the_tables_exist_but_the_indexes_are_missing(): void
    {
        Schema::table('promotion_conversion_events', function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->dropIndex('promotion_kwai_pending');
            $table->dropIndex('promotion_meta_pending');
        });
        $migration = require database_path('migrations/2026_12_03_020000_create_promotion_tracking.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex('promotion_conversion_events', 'promotion_kwai_pending'));
        $this->assertTrue(Schema::hasIndex('promotion_conversion_events', 'promotion_meta_pending'));
    }

    public function test_legacy_promotion_links_use_the_configured_member_site_domain(): void
    {
        config(['app.url' => 'https://rank.09vip.cc']);
        $defaultDomain = app(\App\Pwa\PwaConfiguration::class)->read()['host'];
        $legacy = PromotionChannel::create(['name' => 'Legacy channel']);
        $assigned = PromotionChannel::create(['name' => 'Assigned channel', 'promotion_host' => 'promo.example.test']);

        $this->assertSame('https://'.$defaultDomain.'/go/'.$legacy->code, $legacy->promotionUrl());
        $this->assertSame('https://promo.example.test/go/'.$assigned->code, $assigned->promotionUrl());
    }

    public function test_channel_list_can_create_a_channel_and_save_daily_expenses(): void
    {
        $domains = collect(['promo', 'kwai', 'facebook'])->map(fn ($host) => \App\Models\SiteDomain::create([
            'host' => $host.'.test', 'purpose' => 'channel',
        ]));
        $admin = \App\Models\User::factory()->create();
        $admin->forceFill(['panel_enabled' => true])->save();
        $admin->roles()->attach(\App\Models\AdminRole::create([
            'name' => 'Promotion manager', 'permissions' => ['members.view', 'members.manage-promotion-channels'],
        ]));
        $this->actingAs($admin, 'web');
        $this->get('/admin/promotion-channels')->assertOk()->assertDontSee('回传配置');
        $this->get('/admin/promotion-channels/create')->assertOk();
        \Livewire\Livewire::test(\App\Filament\Resources\PromotionChannelResource\Pages\CreatePromotionChannel::class)
            ->fillForm(['name' => 'Ground team', 'notes' => 'East entrance', 'site_domain_id' => $domains[0]->id])
            ->call('create')->assertHasNoErrors();
        $channel = PromotionChannel::query()->sole();
        \Livewire\Livewire::test(\App\Filament\Resources\PromotionChannelResource\Pages\ListPromotionChannels::class)
            ->assertCanSeeTableRecords([$channel])
            ->callAction(\Filament\Actions\Testing\TestAction::make('expense')->table($channel), data: [
                'date' => '2026-11-27', 'amount' => '25.00',
            ])->assertHasNoErrors();
        $this->assertDatabaseHas('promotion_expenses', ['promotion_channel_id' => $channel->id, 'amount_cents' => 2500]);

        $this->assertNull($channel->meta_pixel_id);
        $this->assertNull($channel->kwai_pixel_id);
        $createPage = \App\Filament\Resources\PromotionChannelResource\Pages\CreatePromotionChannel::class;
        \Livewire\Livewire::test($createPage)
            ->assertFormFieldIsHidden('meta_pixel_id')->assertFormFieldIsHidden('kwai_pixel_id')
            ->fillForm(['name' => 'Kwai ads', 'promotion_method' => 'kwai', 'kwai_pixel_id' => 'KWAI-1', 'site_domain_id' => $domains[1]->id])
            ->assertFormFieldIsHidden('meta_pixel_id')->assertFormFieldIsVisible('kwai_access_token')
            ->call('create')->assertHasFormErrors(['kwai_access_token' => 'required'])
            ->fillForm(['kwai_access_token' => 'token-fixture'])->call('create')->assertHasNoFormErrors();
        $kwai = PromotionChannel::where('name', 'Kwai ads')->sole();
        $this->assertSame('KWAI-1', $kwai->kwai_pixel_id);
        $this->assertSame('token-fixture', $kwai->kwai_access_token);
        $this->assertNull($kwai->meta_pixel_id);

        \Livewire\Livewire::test($createPage)
            ->fillForm(['name' => 'Facebook ads', 'promotion_method' => 'kwai', 'kwai_pixel_id' => 'unused', 'kwai_access_token' => 'unused-token', 'site_domain_id' => $domains[2]->id])
            ->fillForm(['promotion_method' => 'facebook', 'meta_pixel_id' => '1234567891'])
            ->assertFormFieldIsVisible('meta_pixel_id')->assertFormFieldIsHidden('kwai_pixel_id')
            ->call('create')->assertHasNoFormErrors();
        $facebook = PromotionChannel::where('name', 'Facebook ads')->sole();
        $this->assertSame('1234567891', $facebook->meta_pixel_id);
        $this->assertNull($facebook->kwai_pixel_id);
        $this->assertNull($facebook->kwai_access_token);
    }

    public function test_channel_list_edits_and_deletes_channels_with_history(): void
    {
        $admin = \App\Models\User::factory()->create();
        $admin->forceFill(['panel_enabled' => true])->save();
        $role = \App\Models\AdminRole::create([
            'name' => 'Promotion manager', 'permissions' => ['members.view', 'members.manage-promotion-channels'],
        ]);
        $admin->roles()->attach($role);
        $this->actingAs($admin, 'web');

        $channel = PromotionChannel::create(['name' => 'Original', 'promotion_host' => 'promo.example.test']);
        $channel->forceFill(['kwai_pixel_id' => 'KWAI-1', 'kwai_access_token' => 'existing-token'])->save();
        $member = Member::create([
            'phone' => '11912345678', 'password' => 'example-pass-123', 'promotion_channel_id' => $channel->id,
        ]);
        app(\App\Promotion\PromotionReport::class)->saveExpense($channel, '2026-11-27', '25.00');
        $url = route('promotion.visit', ['channel' => $channel->code], absolute: false);
        $edit = \Filament\Actions\Testing\TestAction::make('edit')->table($channel);
        $delete = \Filament\Actions\Testing\TestAction::make('delete')->table($channel);
        $list = \App\Filament\Resources\PromotionChannelResource\Pages\ListPromotionChannels::class;
        \Livewire\Livewire::test($list)
            ->mountAction($edit)
            ->assertSchemaStateSet(['promotion_method' => 'kwai', 'kwai_pixel_id' => 'KWAI-1', 'kwai_access_token' => null])
            ->fillForm(['name' => 'Updated', 'notes' => 'Updated notes'])
            ->callMountedAction()->assertHasNoActionErrors();
        $channel->refresh();
        $this->assertSame('Updated', $channel->name);
        $this->assertSame('Updated notes', $channel->notes);
        $this->assertSame('existing-token', $channel->kwai_access_token);
        $this->assertSame('https://promo.example.test'.$url, $channel->promotionUrl());
        $this->get($url)->assertRedirect('/');

        \Livewire\Livewire::test($list)->callAction($edit, data: [
            'name' => 'Updated', 'promotion_method' => 'facebook', 'meta_pixel_id' => '12345678',
        ])->assertHasNoActionErrors();
        $channel->refresh();
        $this->assertSame('12345678', $channel->meta_pixel_id);
        $this->assertNull($channel->kwai_access_token);
        $this->assertNull($channel->kwai_pixel_id);
        $this->get($url)->assertRedirect('/');
        $click = DB::table('promotion_clicks')->where('promotion_channel_id', $channel->id)->value('id');
        $request = \Illuminate\Http\Request::create('/', cookies: [
            'promotion_visit' => implode(':', ['visitor', $channel->id, now()->timestamp, $click]),
        ]);
        $attribution = app(\App\Promotion\PromotionAttribution::class);
        $this->assertSame($channel->id, $attribution->channelId($request));
        $this->assertSame($click, $attribution->clickId($request));
        $this->assertSame('12345678', app(PromotionTracking::class)->view($click)['pixel_id']);

        \Livewire\Livewire::test($list)->callAction($delete)->assertHasNoActionErrors()
            ->assertCanNotSeeTableRecords([$channel]);
        $this->assertSoftDeleted($channel);
        $this->assertTrue($member->fresh()->promotionChannel->is($channel));
        $this->get('/admin/members')->assertOk()->assertSee('Updated（已删除）');
        $this->assertDatabaseHas('promotion_expenses', ['promotion_channel_id' => $channel->id, 'amount_cents' => 2500]);
        $this->assertDatabaseHas('promotion_visits', ['promotion_channel_id' => $channel->id]);
        $this->get($url)->assertNotFound();
        $this->assertNull($attribution->channelId($request));
        $this->assertNull($attribution->clickId($request));
        $this->assertNull(app(PromotionTracking::class)->view($click));

        $other = PromotionChannel::create(['name' => 'Read-only channel']);
        $role->update(['permissions' => ['members.view']]);
        \Livewire\Livewire::test($list)->assertCanSeeTableRecords([$other])
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('edit')->table($other))
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('delete')->table($other));
    }

    public function test_channel_list_defaults_to_thirty_business_dates_and_accepts_a_custom_period(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-07 01:00:00', 'UTC'));
        $admin = \App\Models\User::factory()->create(['panel_enabled' => true]);
        $admin->roles()->attach(\App\Models\AdminRole::create([
            'name' => 'Promotion reader', 'permissions' => ['members.view'],
        ]));
        $this->actingAs($admin, 'web');
        $channel = PromotionChannel::create(['name' => 'Period fixture']);
        foreach (['2026-11-06' => '40.00', '2026-11-07' => '10.00', '2026-12-06' => '20.00', '2026-12-07' => '80.00'] as $date => $expense) {
            app(\App\Promotion\PromotionReport::class)->saveExpense($channel, $date, $expense);
            DB::table('promotion_visits')->insert([
                'promotion_channel_id' => $channel->id, 'business_date' => $date, 'visitor_id' => (string) \Illuminate\Support\Str::uuid(),
            ]);
        }

        $list = \Livewire\Livewire::test(\App\Filament\Resources\PromotionChannelResource\Pages\ListPromotionChannels::class);
        $this->assertSame(['from' => '2026-11-07', 'until' => '2026-12-06'], $list->instance()->getTableFilterState('period'));
        $row = $list->instance()->getTableRecords()->first();
        $this->assertEquals(2, $row->visit_count);
        $this->assertEquals(3000, $row->expense_cents);

        $list->filterTable('period', ['from' => '2026-11-06', 'until' => '2026-11-06']);
        $row = $list->instance()->getTableRecords()->first();
        $this->assertEquals(1, $row->visit_count);
        $this->assertEquals(4000, $row->expense_cents);
    }

    public function test_report_counts_first_post_binding_deposit_once_on_its_business_date(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-27 12:00:00', 'UTC'));
        $channel = PromotionChannel::create(['name' => 'Facebook']);
        $member = Member::create([
            'phone' => '11912345678', 'password' => 'example-pass-123', 'promotion_channel_id' => $channel->id,
        ]);
        $platform = \App\Models\Platform::create([
            'name' => 'Partner', 'promotion_url' => 'https://example.test', 'rating' => 5, 'network' => 'panda',
        ]);
        $binding = \App\Models\PlatformBinding::create([
            'member_id' => $member->id, 'platform_id' => $platform->id, 'platform_account_id' => '123',
            'query_phone' => $member->phone, 'baseline_deposit_cents' => 0, 'baseline_valid_bet_cents' => 0,
            'baseline_observed_at' => now(),
        ]);
        foreach (['2026-11-27 11:00:00', '2026-11-28 02:00:00', '2026-11-28 18:00:00'] as $index => $time) {
            \Illuminate\Support\Facades\DB::table('platform_recharges')->insert([
                'platform_binding_id' => $binding->id, 'network' => 'panda', 'external_id' => (string) $index,
                'amount_cents' => 500, 'recharged_at' => $time, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $platform->forceFill(['active_query_revision' => 1, 'active_query' => []])->save();
        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('promotion-recharges:dispatch')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SyncPromotionRecharges::class,
            fn ($job): bool => $job->bindingId === $binding->id && $job->page === 1);

        $report = app(\App\Promotion\PromotionReport::class);
        $report->saveExpense($channel, '2026-11-27', '300.00');
        $friday = $report->query(PromotionChannel::query(), '2026-11-27', '2026-11-27')->sole();
        $saturday = $report->query(PromotionChannel::query(), '2026-11-28', '2026-11-28')->sole();
        $this->assertEquals(1, $friday->deposit_count);
        $this->assertEquals(1, $friday->registration_count);
        $this->assertEquals(30000, $friday->expense_cents);
        $this->assertEquals(0, $saturday->deposit_count);
        $this->assertNull($saturday->expense_cents);
    }

    public function test_channel_visits_count_unique_client_ips_across_the_selected_period(): void
    {
        $channel = PromotionChannel::create(['name' => 'IP report fixture']);
        $url = '/go/'.$channel->code;
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-06 16:00:00', 'UTC'));
        $first = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])->get($url)->assertRedirect('/');
        $this->get($url, ['CF-Connecting-IP' => '203.0.113.23'])->assertRedirect('/');
        $this->withCookie('promotion_visit', $first->getCookie('promotion_visit')->getValue());
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.22'])->get($url)->assertRedirect('/');
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])
            ->get($url, ['CF-Connecting-IP' => '2001:db8::1'])->assertRedirect('/');
        $this->get($url, ['CF-Connecting-IP' => '2001:db8:0:0:0:0:0:1'])->assertRedirect('/');

        $this->travel(1)->days();
        $this->withServerVariables(['REMOTE_ADDR' => '::ffff:203.0.113.11'])->get($url)->assertRedirect('/');
        $report = app(\App\Promotion\PromotionReport::class);
        $this->assertEquals(3, $report->query(PromotionChannel::query(), '2026-12-06', '2026-12-07')->sole()->visit_count);
        $this->assertEquals(1, $report->query(PromotionChannel::query(), '2026-12-07', '2026-12-07')->sole()->visit_count);
        $this->assertDatabaseCount('promotion_visits', 4);

        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])->get($url)->assertRedirect('/');
        $this->assertDatabaseCount('promotion_visits', 4);
        $legacyVisitor = (string) \Illuminate\Support\Str::uuid();
        foreach (['2026-12-05', '2026-12-06'] as $date) {
            DB::table('promotion_visits')->insert([
                'promotion_channel_id' => $channel->id, 'business_date' => $date, 'visitor_id' => $legacyVisitor,
            ]);
        }
        $this->assertEquals(4, $report->query(PromotionChannel::query(), '2026-12-05', '2026-12-07')->sole()->visit_count);
    }

    public function test_landing_requests_use_separate_rate_limits_for_clients_on_the_same_trusted_proxy(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10']);
        $path = '/api/v1/promotion-events/view';
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $this->postJson($path, [], ['CF-Connecting-IP' => '203.0.113.11'])->assertOk();
        }
        $this->postJson($path, [], ['CF-Connecting-IP' => '203.0.113.11'])->assertTooManyRequests();
        $this->postJson($path, [], ['CF-Connecting-IP' => '203.0.113.22'])->assertOk();
    }

    public function test_latest_promotion_visit_is_deduplicated_and_persisted_on_registration(): void
    {
        $first = PromotionChannel::create(['name' => 'Facebook']);
        $last = PromotionChannel::create(['name' => 'SMS']);
        $visit = $this->get("/go/{$first->code}")->assertRedirect('/');
        $this->withCookie('promotion_visit', $visit->getCookie('promotion_visit')->getValue());
        $visit = $this->get("/go/{$last->code}")->assertRedirect('/');
        $this->withCookie('promotion_visit', $visit->getCookie('promotion_visit')->getValue());
        $this->get("/go/{$last->code}")->assertRedirect('/');
        $this->assertDatabaseCount('promotion_visits', 2);

        Log::spy();
        $code = null;
        $this->postJson('/api/v1/auth/sms-code', [
            'phone' => '11912345678', 'purpose' => 'register',
        ])->assertAccepted();
        Log::shouldHaveReceived('debug')->withArgs(
            function (string $message, array $context) use (&$code): bool {
                $code = $context['code'] ?? null;

                return $message === 'Local SMS simulation' && is_string($code);
            }
        );

        $this->withCredentials()->postJson('/api/v1/auth/register', [
            'phone' => '11912345678', 'password' => 'example-pass-123', 'code' => $code,
        ])->assertCreated();
        $this->assertEquals($last->id, Member::query()->sole()->promotion_channel_id);
    }

    public function test_channel_domain_tracks_direct_visits_and_has_priority_over_another_channels_cookie(): void
    {
        $domain = \App\Models\SiteDomain::create(['host' => 'promo.com.br', 'purpose' => 'channel']);
        $channel = (new PromotionChannel)->savePromotionSettings([
            'name' => 'Domain channel', 'site_domain_id' => $domain->id,
            'promotion_method' => 'facebook', 'meta_pixel_id' => '1234567890',
        ]);
        $other = PromotionChannel::create(['name' => 'Legacy channel']);
        $origin = 'https://www.'.$domain->host;
        $visit = $this->get("/go/{$other->code}")->assertRedirect('/');
        $this->withCredentials()->withCookie('promotion_visit', $visit->getCookie('promotion_visit')->getValue());
        $response = $this->postJson($origin.'/api/v1/promotion-events/view', [], ['Referer' => $origin.'/?fbclid=direct'])
            ->assertOk()->assertJsonPath('data.pixel_id', '1234567890')->assertCookie('promotion_visit');
        $this->withCookie('promotion_visit', $response->getCookie('promotion_visit')->getValue());
        $this->postJson($origin.'/api/v1/promotion-events/view')->assertJsonPath('data.event_id', $response->json('data.event_id'));
        $this->assertSame(1, DB::table('promotion_visits')->where('promotion_channel_id', $channel->id)->count());
        $this->assertSame(1, DB::table('promotion_clicks')->where('promotion_channel_id', $channel->id)->count());

        Log::spy();
        $code = null;
        $this->postJson($origin.'/api/v1/auth/sms-code', ['phone' => '11912345678', 'purpose' => 'register'])->assertAccepted();
        Log::shouldHaveReceived('debug')->withArgs(function (string $message, array $context) use (&$code): bool {
            $code = $context['code'] ?? null;

            return $message === 'Local SMS simulation' && is_string($code);
        });
        $this->postJson($origin.'/api/v1/auth/register', ['phone' => '11912345678', 'password' => 'example-pass-123', 'code' => $code])
            ->assertCreated()->assertJsonPath('has_ad_tracking', true);
        $this->assertSame($channel->id, Member::query()->sole()->promotion_channel_id);

        $this->travel(20)->days();
        $returnVisit = $this->postJson($origin.'/api/v1/promotion-events/view')
            ->assertJsonPath('data.event_id', $response->json('data.event_id'));
        $this->withCookie('promotion_visit', $returnVisit->getCookie('promotion_visit')->getValue())->travel(11)->days();
        $this->assertNotSame($response->json('data.event_id'),
            $this->postJson($origin.'/api/v1/promotion-events/view')->assertOk()->json('data.event_id'));

        $secondDomain = \App\Models\SiteDomain::create(['host' => 'second.test', 'purpose' => 'channel']);
        (new PromotionChannel)->savePromotionSettings(['name' => 'Other domain channel', 'site_domain_id' => $secondDomain->id]);
        $this->get('https://'.$secondDomain->host.'/go/'.$channel->code.'?fbclid=original')
            ->assertRedirect('https://'.$domain->host.'/go/'.$channel->code.'?fbclid=original');

        $attribution = app(\App\Promotion\PromotionAttribution::class);
        $direct = \Illuminate\Http\Request::create($origin.'/api/v1/auth/register');
        $this->assertSame($channel->id, $attribution->channelId($direct));
        $this->assertSame($channel->id, $attribution->channelId(\Illuminate\Http\Request::create('https://mail.'.$domain->host.'/')));
        $this->assertNull($attribution->channelId(\Illuminate\Http\Request::create('https://notpromo.com.br/')));
        $channel->delete();
        $this->assertNull($attribution->channelId($direct));
    }

    public function test_tracked_channel_records_the_three_conversions_and_keeps_credentials_on_the_server(): void
    {
        $channel = PromotionChannel::create(['name' => 'Paid channel']);
        $channel->forceFill(['meta_pixel_id' => '1234567890', 'kwai_pixel_id' => 'KWAI-1', 'kwai_access_token' => 'test-access-token'])->save();
        $this->assertNotSame('test-access-token', $channel->getRawOriginal('kwai_access_token'));
        $this->assertArrayNotHasKey('kwai_access_token', $channel->toArray());
        $visit = $this->get("/go/{$channel->code}?click_id=paid-click&fbclid=meta-click")->assertRedirect('/?fbclid=meta-click');
        $this->withCredentials()->withCookie('promotion_visit', $visit->getCookie('promotion_visit')->getValue());
        $viewId = $this->postJson('/api/v1/promotion-events/view')->assertOk()
            ->assertJsonPath('data.event_name', 'PageView')->assertJsonPath('data.pixel_id', '1234567890')->json('data.event_id');
        $this->postJson('/api/v1/promotion-events/view')->assertJsonPath('data.event_id', $viewId);

        Log::spy();
        $code = null;
        $this->postJson('/api/v1/auth/sms-code', ['phone' => '11912345678', 'purpose' => 'register'])->assertAccepted();
        Log::shouldHaveReceived('debug')->withArgs(function (string $message, array $context) use (&$code): bool {
            $code = $context['code'] ?? null;

            return $message === 'Local SMS simulation' && is_string($code);
        });
        $this->postJson('/api/v1/auth/register', ['phone' => '11912345678', 'password' => 'example-pass-123', 'code' => $code])
            ->assertCreated()->assertJsonPath('has_ad_tracking', true)->assertJsonMissingPath('promotion_click_id');

        $member = Member::query()->sole();
        $quote = (new PointQuote)->forceFill(['id' => 17, 'confirmed_at' => now(), 'rebate_cents' => 100,
            'snapshot' => ['deposit_cents' => 10055]]);
        app(PromotionTracking::class)->rebated($member, $quote);
        app(PromotionTracking::class)->rebated($member, $quote);
        $this->assertDatabaseCount('promotion_conversion_events', 3);

        Http::fake(['https://www.adsnebula.com/*' => Http::response(['code' => 0])]);
        $this->artisan('promotion-events:send')->assertSuccessful();
        $this->artisan('promotion-events:send')->assertSuccessful();
        Http::assertSentCount(3);
        $sent = Http::recorded()->map(function (array $exchange): string {
            parse_str(parse_url($exchange[0]->url(), PHP_URL_QUERY), $parameters);
            $this->assertSame('paid-click', $parameters['clickid']);
            $this->assertSame('test-access-token', $parameters['access_token']);

            return $parameters['event_name'];
        })->sort()->values()->all();
        $this->assertSame(['EVENT_COMPLETE_REGISTRATION', 'EVENT_CONTENT_VIEW', 'EVENT_PURCHASE'], $sent);
        $this->assertSame(3, DB::table('promotion_conversion_events')->whereNotNull('kwai_sent_at')->count());

        $this->getJson('/api/v1/promotion-events')->assertUnauthorized();
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $events = collect($this->getJson('/api/v1/promotion-events')->assertOk()->assertJsonCount(2, 'data')->json('data'))->keyBy('event_name');
        $this->assertSame(['currency' => 'BRL', 'value' => 100.55], $events['Purchase']['parameters']);
        $this->assertTrue($events->has('CompleteRegistration'));
        $this->postJson('/api/v1/promotion-events/ack', ['ids' => $events->pluck('event_id')->all()])->assertNoContent();
        $this->getJson('/api/v1/promotion-events')->assertJsonCount(0, 'data');
    }
}
