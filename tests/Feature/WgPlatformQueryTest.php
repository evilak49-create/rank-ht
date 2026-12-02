<?php

namespace Tests\Feature;

use App\Filament\Resources\PlatformResource\Pages\ListPlatforms;
use App\Jobs\PollPlatformRegistration;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\PointRule;
use App\Models\User;
use App\Platforms\PlatformAdministration;
use App\Platforms\PlatformNetwork;
use App\Platforms\PlatformQueryFailure;
use App\Platforms\PlatformRegistration;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WgPlatformQueryTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://wg.example.test/api/foreign/openApi/site/user/memberApi/getAccountDetail';

    private const KEY = 'only-for-testing';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cashback.manual' => true]);
        Http::preventStrayRequests();
    }

    public static function bindingMethods(): array
    {
        return [['manual'], ['callback'], ['poll']];
    }

    public static function accountNames(): array
    {
        return [['65993595451'], ['Player42']];
    }

    public function test_cashback_uses_recent_bound_snapshot_when_wg_no_longer_returns_older_orders(): void
    {
        $this->travelTo(now()->utc()->setDate(2026, 11, 30)->setTime(13, 30));
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $platform = Platform::create(['name' => '777IP', 'promotion_url' => 'https://example.test/register', 'rating' => 5, 'network' => 'wg']);
        $platform->forceFill(['active_query_revision' => 1,
            'active_query' => PlatformNetwork::Wg->queryDriver()->validateConfiguration($this->configuration()),
        ])->save();
        $this->travel(10)->minutes();
        $binding = PlatformBinding::create([
            'member_id' => $member->id, 'platform_id' => $platform->id, 'platform_account_id' => '4000000001',
            'account_name' => 'Player42', 'query_phone' => '', 'baseline_deposit_cents' => 5000,
            'baseline_valid_bet_cents' => 15000, 'baseline_observed_at' => now(),
        ]);
        $fmt = fn (array $data) => Http::response(['code' => 0, 'success' => true, 'data' => base64_encode(
            openssl_encrypt(json_encode($data, JSON_THROW_ON_ERROR), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA),
        )]);
        $paidAt = now()->subMinutes(2)->timestamp;
        $settledAt = now()->subMinutes(2)->setTimezone('Asia/Shanghai')->toDateTimeString();
        Http::fake([
            self::ENDPOINT => fn () => $fmt(['result' => 0, 'accountDetailInfo' => [
                'userIdx' => 4000000001, 'siteCode' => '0025', 'totalPayAmount' => '50', 'validBet' => '150',
                'registerTime' => now()->subMonths(4)->timestamp, 'firstPayTime' => now()->subMonths(4)->timestamp,
            ]]),
            'https://wg.example.test/api/foreign/openApi/proxy/user/finance/payOrder/queryByUser' => function (Request $request) use ($fmt, $member, $paidAt) {
                $filter = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true)['condition'];
                $rows = $filter['startSuccessTime'] === $member->created_at->timestamp ? [[
                    'username' => 4000000001, 'orderNo' => 'recent', 'orderStatus' => 2, 'amount' => '30',
                    'payCurrency' => 'BRL', 'notifyTime' => $paidAt,
                ]] : [];
                return $fmt(['result' => 0, 'list' => $rows, 'total' => count($rows)]);
            },
            'https://wg.example.test/api/foreign/openApi/site/user/betRecords/queryAccountBetRecord' => function (Request $request) use ($fmt, $member, $settledAt) {
                $filter = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true);
                $rows = $filter['startTime'] === $member->created_at->getTimestampMs() ? [[
                    'account' => '4000000001', 'currency' => 'BRL', 'settleStatus' => 2, 'settleTime' => $settledAt,
                    'netProfit' => 0, 'validBet' => '40',
                ]] : [];
                return $fmt(['ownerBetRecordDTOList' => $rows, 'currentPage' => 1, 'total' => count($rows)]);
            },
        ]);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $path = "/api/v1/cashback/{$binding->id}";
        $this->getJson($path)->assertOk()->assertJsonPath('data.observed_deposit_cents', 5000)
            ->assertJsonPath('data.deposit_cents', 3000)->assertJsonPath('data.valid_bet_cents', 4000);
        $this->travel(31)->days();
        $this->getJson($path)->assertOk()->assertJsonPath('data.deposit_cents', 3000);
        Http::assertSentCount(4);
        $binding->forceFill(['cashback_registration_baseline' => null])->save();
        $this->travel(3)->minutes();
        $this->getJson($path)->assertOk()->assertJsonPath('data.observed_deposit_cents', 5000)
            ->assertJsonPath('data.eligibility', 'history_unavailable')->assertJsonPath('data.current_cents', null);
    }

    #[DataProvider('accountNames')]
    public function test_manual_binding_and_totals_support_wg_login_names(string $name): void
    {
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password', 'phone_verified_at' => now()]);
        $platform = Platform::create(['name' => '777IP', 'promotion_url' => 'https://example.test/register', 'rating' => 5, 'network' => 'wg']);
        $platform->forceFill([
            'active_query_revision' => 1,
            'active_query' => PlatformNetwork::Wg->queryDriver()->validateConfiguration($this->configuration()),
        ])->save();
        $usernameQueries = 0;
        Http::fake([self::ENDPOINT => function (Request $request) use ($member, $name, &$usernameQueries) {
            $filter = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true);
            if (isset($filter['mobilePhone'])) {
                return Http::response(['code' => 111100194, 'success' => false]);
            }
            $this->assertSame($name, $filter['username']);
            $usernameQueries++;
            $data = ['result' => 0, 'accountDetailInfo' => [
                'userIdx' => 4000000001, 'siteCode' => '0025', 'registerTime' => now()->subDay()->timestamp,
                'totalPayAmount' => '123.45', 'validBet' => '456.78', 'phone' => $member->phone,
            ]];

            return Http::response(['code' => 0, 'success' => true, 'data' => base64_encode(
                openssl_encrypt(json_encode($data, JSON_THROW_ON_ERROR), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA),
            )]);
        }]);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $id = $this->postJson("/api/v1/platforms/{$platform->id}/binding", ['phone' => $name])
            ->assertCreated()->assertJsonPath('data.platform_account_id', $name)->json('data.id');
        $this->getJson("/api/v1/platform-bindings/{$id}/totals")->assertOk()
            ->assertJsonPath('data.total_deposit_cents', '12345');
        $this->assertDatabaseHas('platform_bindings', ['id' => $id, 'query_phone' => '']);
        $this->assertSame(2, $usernameQueries);
    }

    #[DataProvider('bindingMethods')]
    public function test_wg_can_bind_an_account_registered_before_the_member(string $method): void
    {
        Queue::fake();
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password', 'phone_verified_at' => now()]);
        $platform = Platform::create([
            'name' => 'WG Existing', 'promotion_url' => 'https://example.test/register', 'rating' => 5, 'network' => 'wg',
        ]);
        $platform->forceFill([
            'active_query_revision' => 1,
            'active_query' => PlatformNetwork::Wg->queryDriver()->validateConfiguration($this->configuration()),
        ])->save();
        $this->fakeResponse(['result' => 0, 'accountDetailInfo' => [
            'userIdx' => 4000000001, 'siteCode' => '0025', 'registerTime' => now()->subDay()->timestamp,
            'totalPayAmount' => '123.45', 'validBet' => '456.78',
        ]]);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);

        if ($method === 'manual') {
            $this->postJson("/api/v1/platforms/{$platform->id}/binding", ['phone' => $member->phone])->assertCreated();
        } else {
            $this->postJson("/api/v1/platforms/{$platform->id}/registration")->assertOk();
            if ($method === 'callback') {
                $query = http_build_query(['bd_id' => $member->phone, 'platform' => $platform->name]);
                $this->getJson('/api/v1/platform-autobind?'.$query)->assertOk();
            } else {
                $this->travel(30)->seconds();
                $job = Queue::pushed(PollPlatformRegistration::class)->sole()->withFakeQueueInteractions();
                $job->handle(app(PlatformRegistration::class));
                $job->assertNotReleased();
            }
        }

        $this->assertDatabaseHas('platform_bindings', [
            'member_id' => $member->id, 'platform_id' => $platform->id, 'platform_account_id' => '4000000001',
            'account_name' => $member->phone, 'baseline_deposit_cents' => 12345, 'baseline_valid_bet_cents' => 45678,
        ]);
        $this->assertDatabaseHas('platform_binding_attempts', ['member_id' => $member->id, 'platform_id' => $platform->id, 'status' => 'succeeded']);
    }

    public function test_wg_accepts_https_hostnames_without_a_configured_allowlist(): void
    {
        $driver = PlatformNetwork::Wg->queryDriver();
        $settings = $driver->validateConfiguration([...$this->configuration(), 'endpoint' => 'https://yai65.cg.ink/']);

        $this->assertSame(str_replace('wg.example.test', 'yai65.cg.ink', self::ENDPOINT), $settings['endpoint']);
        $settings = $driver->validateConfiguration([...$this->configuration(), 'endpoint' => 'https://new-wg.example.test/']);
        $this->assertSame(str_replace('wg.example.test', 'new-wg.example.test', self::ENDPOINT), $settings['endpoint']);
        Http::assertNothingSent();
    }

    public function test_wg_rejects_a_local_address_even_without_a_domain_allowlist(): void
    {
        $this->expectException(ValidationException::class);

        PlatformNetwork::Wg->queryDriver()->validateConfiguration([
            ...$this->configuration(), 'endpoint' => 'https://127.0.0.1/',
        ]);
    }

    public function test_interface_test_preserves_and_queries_a_non_phone_account(): void
    {
        $driver = PlatformNetwork::Wg->queryDriver();
        $account = '推广 Test+_@01';
        $configuration = $driver->validateConfiguration([...$this->configuration(), 'test_phone' => $account]);
        $this->assertSame($account, $configuration['test_phone']);
        $this->fakeResponse(['total' => 1, 'list' => [[
            'useridx' => 4000000001, 'currency' => 'BRL', 'totalDeposit' => 0, 'validBet' => 0,
        ]]]);
        $this->assertSame('4000000001', $driver->lookupTestAccount($configuration)?->id);
        Http::assertSent(function (Request $request) use ($account): bool {
            $plain = openssl_decrypt(base64_decode($request['reqData'], true), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA);

            return json_decode($plain, true, flags: JSON_THROW_ON_ERROR) === ['siteCode' => '0025', 'username' => $account];
        });
    }

    public function test_wg_uses_its_own_configuration_and_binds_with_documented_cumulative_amounts(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => 'WG 操作员', 'permissions' => [
            'platforms.view', 'platforms.edit', 'platforms.configure-query', 'platforms.test-query',
        ]]));
        $service = app(PlatformAdministration::class);
        $this->actingAs($operator, 'web');
        Livewire::test(ListPlatforms::class)->callAction('create_platform', [
            'network' => 'wg', 'name' => 'WG test', 'promotion_url' => 'https://example.test/register', 'rating' => '4.8',
        ] + $this->configuration())->assertHasNoActionErrors();
        $platform = Platform::query()->sole();
        $this->assertSame(self::ENDPOINT, $platform->draft_query['endpoint']);
        $this->assertSame('wg', $platform->network->value);
        $this->get('/admin/platforms')->assertOk()->assertSee('WG');
        Livewire::test(ListPlatforms::class)->mountAction(TestAction::make('configure_query')->table($platform))
            ->assertActionDataSet(['site_code' => '0025', 'api_key' => 'test-merchant']);

        $this->fakeResponse(['result' => 0, 'accountDetailInfo' => [
            'userIdx' => 4000000001, 'siteCode' => '0025',
            'totalPayAmount' => '1234.56', 'finalDepositAmount' => 50, 'validBet' => 7654.321,
            'email' => 'ignored@example.test',
        ]]);
        $this->assertSame('passed', $service->testQuery($platform, $operator));
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password', 'phone_verified_at' => now()]);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $bindingId = $this->postJson("/api/v1/platforms/{$platform->id}/binding", ['phone' => $member->phone])
            ->assertCreated()->assertJsonPath('data.platform_account_id', $member->phone)->assertDontSee('ignored@example.test')->json('data.id');
        $this->assertDatabaseHas('platform_bindings', [
            'platform_id' => $platform->id, 'baseline_deposit_cents' => 123456, 'baseline_valid_bet_cents' => 765432,
        ]);

        $this->postJson("/api/v1/platform-bindings/{$bindingId}/point-quotes")->assertCreated()
            ->assertJsonPath('data.observed_deposit_cents', 123456)->assertJsonPath('data.observed_valid_bet_cents', 765432)
            ->assertJsonPath('data.eligibility', 'no_deposit');

        Http::assertSentCount(3);
        Http::assertSent(function (Request $request): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame(self::ENDPOINT, $request->url());
            $this->assertSame('test-merchant', $request['apiKey']);
            $this->assertMatchesRegularExpression('/^[0-9]{10}$/', (string) $request['reqTime']);
            $this->assertSame(
                md5("apiKey=test-merchant&reqData={$request['reqData']}&reqTime={$request['reqTime']}&secretKey=".self::KEY),
                $request['sign'],
            );
            $plain = openssl_decrypt(base64_decode($request['reqData'], true), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA);
            $this->assertSame(['siteCode' => '0025', 'mobilePhone' => '11912345678'], json_decode($plain, true, flags: JSON_THROW_ON_ERROR));

            return true;
        });
    }

    public function test_wg_does_not_treat_an_incomplete_money_response_as_zero(): void
    {
        $this->fakeResponse(['result' => 0, 'accountDetailInfo' => [
            'userIdx' => 4000000001, 'siteCode' => '0025', 'totalPayAmount' => '0',
        ]]);
        $driver = PlatformNetwork::from('wg')->queryDriver();
        try {
            $driver->lookup($driver->validateConfiguration($this->configuration()), '11912345678');
            $this->fail('Missing valid wager total must fail the lookup.');
        } catch (PlatformQueryFailure $failure) {
            $this->assertSame('schema', $failure->kind);
        }
    }

    public function test_wg_reads_only_the_configured_signed_profit_with_the_declared_units(): void
    {
        $this->fakeResponse(['result' => 0, 'accountDetailInfo' => [
            'userIdx' => 4000000001, 'siteCode' => '0025', 'totalPayAmount' => '500',
            'validBet' => '500', 'verifiedNetLoss' => '501.25',
        ]]);
        $driver = PlatformNetwork::Wg->queryDriver();
        $configuration = $driver->validateConfiguration($this->configuration() + [
            'net_profit_field' => 'verifiedNetLoss', 'net_profit_unit' => 'brl', 'net_profit_direction' => 'loss_positive',
        ]);

        $this->assertSame(-50_125, $driver->lookup($configuration, '11912345678')?->netProfit?->cents);
        $this->assertNull($driver->lookup($driver->validateConfiguration($this->configuration()), '11912345678')?->netProfit);
    }

    public function test_wg_rescue_uses_cumulative_daily_profit_and_establishes_a_baseline(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-28T08:00:00Z'));
        $driver = PlatformNetwork::Wg->queryDriver();
        $platform = Platform::create([
            'name' => 'WG Rescue', 'promotion_url' => 'https://wg.example.test', 'rating' => 5,
            'network' => 'wg', 'guarantee_amount_brl' => 1000,
        ]);
        $platform->forceFill(['active_query_revision' => 1, 'active_query' => $driver->validateConfiguration($this->configuration())])->save();
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $member->forceFill(['created_at' => now()->subHour()])->save();
        $binding = PlatformBinding::create([
            'member_id' => $member->id, 'platform_id' => $platform->id, 'platform_account_id' => '4000000001',
            'query_phone' => $member->phone, 'baseline_deposit_cents' => 3000, 'baseline_valid_bet_cents' => 5500,
            'baseline_observed_at' => now(),
        ]);
        DB::table('rescue_fund_settings')->where('id', 1)->update([
            'enabled' => true, 'loss_percent_micros' => 90_000_000,
            'max_wager_tier_micros' => 2_000_000, 'percent_micros' => 3_000_000,
        ]);

        $start = now()->setTime(3, 0)->timestamp;
        $envelope = static fn (array $data) => Http::response([
            'code' => 0, 'success' => true,
            'data' => base64_encode(openssl_encrypt(json_encode($data, JSON_THROW_ON_ERROR), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA)),
        ]);
        Http::fake([
            self::ENDPOINT => function () use ($envelope) {
                return $envelope(['result' => 0, 'accountDetailInfo' => [
                    'userIdx' => 4000000001, 'siteCode' => '0025', 'registerTime' => now()->setDate(2026, 11, 28)->setTime(4, 0)->timestamp,
                    'totalPayAmount' => '110', 'validBet' => '125', 'firstPayTime' => now()->setDate(2026, 11, 28)->setTime(6, 30)->timestamp,
                ]]);
            },
            'https://wg.example.test/api/foreign/openApi/proxy/user/finance/payOrder/queryByUser' => function (Request $request) use ($envelope, $member) {
                $parameters = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true);
                $this->assertSame('4000000001', $parameters['condition']['userIds']);
                $row = ['username' => '4000000001', 'orderStatus' => 2, 'payCurrency' => 'BRL'];

                return $envelope(['result' => 0, 'total' => 3, 'list' => [
                    $row + ['orderNo' => 'before-registration', 'amount' => '10', 'notifyTime' => $member->created_at->timestamp - 1800],
                    $row + ['orderNo' => 'at-registration', 'amount' => '20', 'notifyTime' => $member->created_at->timestamp],
                    $row + ['orderNo' => 'after-binding', 'amount' => '80', 'notifyTime' => $member->created_at->timestamp + 7200],
                ]]);
            },
            'https://wg.example.test/api/foreign/openApi/site/user/betRecords/queryAccountBetRecord' => function (Request $request) use ($envelope, $member) {
                $parameters = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true);
                $this->assertSame('4000000001', (string) $parameters['account']);
                if ($parameters['startTime'] === $member->created_at->getTimestampMs()) {
                    $this->assertSame(now()->getTimestampMs() - 1, $parameters['endTime']);
                } else {
                    $this->assertSame($member->created_at->getTimestampMs() - 1, $parameters['endTime']);
                }

                return $envelope(['total' => 2, 'currentPage' => 1, 'ownerBetRecordDTOList' => [
                    ['account' => '4000000001', 'currency' => 'BRL', 'settleStatus' => 2, 'settleTime' => '2026-11-28 14:00:00',
                        'netProfit' => '-10.25', 'validBet' => '25'],
                    ['account' => '4000000001', 'currency' => 'BRL', 'settleStatus' => 2, 'settleTime' => '2026-11-28 16:00:00',
                        'netProfit' => '-10', 'validBet' => '10'],
                ]]);
            },
            'https://wg.example.test/api/foreign/openApi/proxy/site/statistics/memberDaily' => function (Request $request) use ($envelope, $start) {
                $parameters = json_decode(openssl_decrypt(base64_decode($request['reqData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA), true);
                $this->assertSame(4000000001, $parameters['userIdx']);
                $this->assertSame($start, $parameters['startTime']);
                $this->assertSame('BRL', $parameters['currency']);
                $nextPage = isset($parameters['cursor']);

                return $envelope([
                    'list' => [[
                        'userIdx' => 4000000001, 'currency' => 'BRL',
                        'createTime' => $nextPage ? $start + 86400 : $start, 'profitLose' => $nextPage ? '-100.50' : '-10.25',
                    ]],
                    'hasMore' => ! $nextPage, 'cursor' => $nextPage ? '' : 'next',
                ]);
            },
        ]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-29T15:05:00Z'));
        PointRule::query()->firstOrFail()->forceFill(['rebate_tiers' => [
            ['multiplier_micros' => 1_000_000, 'percent_micros' => 1_000_000],
        ]])->save();
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $this->getJson("/api/v1/cashback/{$binding->id}")->assertOk()
            ->assertJsonPath('data.deposit_cents', 10_000)->assertJsonPath('data.valid_bet_cents', 10_000)
            ->assertJsonPath('data.current_cents', 100);
        app(\App\Points\PointSettlement::class)->dispatchDaily($binding->id, '2026-11-29');
        $this->assertSame(100, $member->refresh()->available_balance_cents);
        $this->assertSame('1000', \App\Models\PointQuote::query()->sole()->snapshot['net_loss_cents']);
        $this->getJson("/api/v1/cashback/{$binding->id}")->assertOk()
            ->assertJsonPath('data.deposit_cents', 0)->assertJsonPath('data.current_cents', 0);
        $this->getJson('/api/v1/rescue-fund')->assertOk()
            ->assertJsonPath('data.0.net_loss_cents', 10_050)->assertJsonPath('data.0.amount_cents', 300);
        $baseline = $binding->refresh()->rescue_baseline;
        $this->assertSame(1000, $baseline['deposit_cents']);
        $this->assertSame(-1025, $baseline['net_profit_cents']);
        $this->assertSame(2500, $baseline['valid_bet_cents']);
        $this->assertSame($member->created_at->toISOString(), $baseline['observed_at']);

        $binding->forceFill(['rescue_baseline' => [
            'observed_at' => now()->toISOString(), 'net_profit_cents' => -11_075,
        ]])->save();
        $this->getJson('/api/v1/rescue-fund')->assertOk()->assertJsonPath('data.0.amount_cents', 300);
        $this->postJson("/api/v1/rescue-fund/{$binding->id}/claim", ['request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.amount_cents', 300);
        $this->travel(1)->minutes();
        $this->getJson('/api/v1/rescue-fund')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(-11_075, $binding->refresh()->rescue_baseline['net_profit_cents']);
    }

    public function test_wg_reports_ip_allowlist_rejection_for_the_live_gateway_code(): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'code' => 1116001004, 'success' => false, 'failed' => true, 'data' => 'gateway error',
        ])]);
        $driver = PlatformNetwork::Wg->queryDriver();

        try {
            $driver->lookupTestAccount($driver->validateConfiguration($this->configuration()));
            $this->fail('The gateway explicitly rejected the source IP.');
        } catch (PlatformQueryFailure $failure) {
            $this->assertSame('ip_not_allowed', $failure->kind);
            $this->assertSame('WG 出口 IP 不在白名单范围，请联系 WG 核对站点配置', $failure->getMessage());
        }
    }

    public function test_wg_interface_test_can_capture_the_original_response_body(): void
    {
        $body = "{\n  \"code\":1116001004, \"data\":\"trace-id\", \"failed\":true\n}";
        Http::fake([self::ENDPOINT => Http::response($body)]);
        $driver = PlatformNetwork::Wg->queryDriver();
        $captured = null;

        try {
            $driver->lookupTestAccount($driver->validateConfiguration($this->configuration()), function (string $response) use (&$captured): void {
                $captured = $response;
            });
            $this->fail('The gateway explicitly rejected the source IP.');
        } catch (PlatformQueryFailure $failure) {
            $this->assertSame('ip_not_allowed', $failure->kind);
        }

        $this->assertSame($body, $captured);
    }

    public function test_admin_query_notification_shows_the_provider_body_or_explains_its_absence(): void
    {
        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => 'WG diagnostics', 'permissions' => [
            'platforms.view', 'platforms.configure-query', 'platforms.test-query',
        ]]));
        $platform = (new Platform)->forceFill([
            'network' => 'wg',
            'name' => 'WG test',
            'promotion_url' => 'https://example.test/register',
            'rating' => '5.0',
            'draft_query' => PlatformNetwork::Wg->queryDriver()->validateConfiguration($this->configuration()),
        ]);
        $platform->save();
        $this->actingAs($operator, 'web');

        $body = '{"code":1116001004,"data":"'.str_repeat('pJL2', 5500).'</textarea><script>trace</script>"}';
        Http::fake([self::ENDPOINT => Http::sequence()->push($body)->push('', 502)]);
        $action = TestAction::make('test_query')->table($platform);

        Livewire::test(ListPlatforms::class)->callAction($action)
            ->assertNotified(Notification::make()->danger()->persistent()
                ->title(PlatformQueryFailure::label('ip_not_allowed'))
                ->view('filament.platforms.query-response', ['responseBody' => $body]));
        $notification = Notification::make()->danger()->persistent()->title('测试结果')
            ->view('filament.platforms.query-response', ['responseBody' => $body]);
        $html = Notification::fromArray($notification->toArray())->toHtml();
        $this->assertStringContainsString(e($body), $html);
        $this->assertStringNotContainsString('<script>trace</script>', $html);
        Livewire::test(ListPlatforms::class)->callAction($action)
            ->assertNotified(Notification::make()->danger()->persistent()
                ->title(PlatformQueryFailure::label('transient'))->body('服务商返回了空响应（HTTP 502）。'));
    }

    private function configuration(): array
    {
        return [
            'endpoint' => 'https://wg.example.test', 'site_code' => '0025', 'api_key' => 'test-merchant',
            'secret_key' => self::KEY, 'test_phone' => '11912345678',
        ];
    }

    private function fakeResponse(array $data): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'code' => 0, 'success' => true,
            'data' => base64_encode(openssl_encrypt(json_encode($data, JSON_THROW_ON_ERROR), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA)),
        ])]);
    }
}
