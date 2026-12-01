<?php

namespace Tests\Feature;

use App\Filament\Resources\PixPayoutChannelResource\Pages\ListPixPayoutChannels;
use App\Filament\Resources\PixPayoutResource;
use App\Filament\Resources\PixPayoutResource\Pages\ListPixPayouts;
use App\Filament\Resources\PixWithdrawalResource\Pages\ListPixWithdrawals;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\PixPayoutChannel;
use App\Models\PixWithdrawal;
use App\Models\User;
use App\RedPackets\ExternalPixChannel;
use App\RedPackets\PixDelivery;
use App\RedPackets\PixWithdrawals;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExternalPixPayoutTest extends TestCase
{
    use RefreshDatabase;

    public static function providers(): array
    {
        return [
            ['u2cpay', 'merchantId', 'accountNo', 'SUCCESS', false],
            ['u2cpay', 'merchantId', 'accountNo', 'PAID', false],
            ['u2cpay', 'merchantId', 'accountNo', 'PAID', true],
            ['4zpay', 'merchantNo', 'account', 'SUCCESS', false],
        ];
    }

    #[DataProvider('providers')]
    public function test_approval_submits_once_and_only_a_matching_callback_can_settle(string $driver, string $merchantField, string $accountField, string $status, bool $form): void
    {
        [$order, $operator, $channel, $config] = $this->fixture($driver);
        $subject = app(PixWithdrawals::class);
        $choice = 'provider:'.$channel->id;
        $this->assertArrayHasKey($choice, $subject->payoutOptions($order));
        Http::fake([$config['balance'] => Http::response(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 400]]])]);
        $subject->approve($order, $operator, $choice, 'Nome Alterado');
        $order->refresh();
        $this->assertStringNotContainsString('fixture-secret', (string) DB::table('pix_withdrawals')->value('payout_configuration'));
        $this->assertArrayNotHasKey('payout_configuration', $order->toArray());

        $payload = [$merchantField => 'fixture-merchant', 'merchantOrderNo' => $driver === 'u2cpay' ? $order->payout_number : $order->order_number,
            'orderNo' => 'provider-ref', 'status' => $status, 'currency' => 'BRL', 'amount' => 400];
        Http::fake([
            $config['create'] => Http::response(['success' => true, 'data' => $payload]),
        ])->preventStrayRequests();
        $delivery = app(PixDelivery::class);
        $delivery->process($order->task->id);
        $this->assertSame('processing', $order->refresh()->status);
        $this->assertSame('provider-ref', $order->channel_reference);
        Http::assertSent(function (Request $request) use ($config, $accountField, $merchantField, $order, $payload, $driver): bool {
            if ($request->url() !== $config['create']) {
                return false;
            }
            $sent = $request->data();
            $signature = $sent['sign'];
            unset($sent['sign']);

            return $request->hasHeader('Content-Type', $driver === 'u2cpay' ? 'application/x-www-form-urlencoded' : 'application/json')
                && $sent[$accountField] === $order->cpf_snapshot && $sent[$merchantField] === 'fixture-merchant'
                && $sent['accountType'] === 'PIX_CPF' && (string) $sent['amount'] === '400'
                && $sent['merchantOrderNo'] === $payload['merchantOrderNo']
                && $sent['accountName'] === 'Nome De Teste'
                && $signature === ExternalPixChannel::signature($sent, 'fixture-secret');
        });

        $this->travel(2)->days();
        $delivery->process($order->task->id);
        $this->assertSame('processing', $order->refresh()->status);
        $this->assertSame(400, $order->member->held_balance_cents);
        Http::assertNotSent(fn (Request $request) => $request->url() === $config['query']);

        $url = '/api/v1/pix/provider-callback/'.$channel->id;
        $signed = $payload + ['sign' => ExternalPixChannel::signature($payload, 'fixture-secret')];
        $server = ['REMOTE_ADDR' => '192.0.2.30', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        if ($form) {
            $this->call('POST', $url, [], [], [], array_replace($server, ['CONTENT_TYPE' => 'text/plain']), http_build_query($signed))
                ->assertStatus(400);
            $this->call('POST', $url, [], [], [], $server, http_build_query(
                array_replace($signed, ['merchantOrderNo' => '', 'out_trade_no' => str_replace('-', '', $order->order_number)])
            ))->assertStatus(400);
            $this->call('POST', $url, [], [], [], $server, http_build_query($signed).'&amount=400')->assertStatus(400);
            $this->call('POST', $url, [], [], [], $server, http_build_query(array_replace($signed, ['amount' => 401])))->assertForbidden();
            $this->call('POST', $url, [], [], [], $server, http_build_query($signed))->assertOk()->assertContent('success');
        } else {
            if ($driver === '4zpay') {
                $this->call('POST', $url, [], [], [], $server, http_build_query($signed))->assertStatus(400);
            }
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.30'])->postJson($url, $signed)->assertOk();
        }
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertNotNull($order->callback_received_at);
        $this->assertSame(0, $order->member->held_balance_cents);
    }

    public function test_u2cpay_missing_legacy_attempt_can_be_cancelled_and_approved_again_without_a_second_hold(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('u2cpay');
        Http::fake([$config['balance'] => Http::response(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 400]]])]);
        $withdrawals = app(PixWithdrawals::class);
        $delivery = app(PixDelivery::class);
        $withdrawals->approve($order, $operator, 'provider:'.$channel->id);
        $order->refresh();
        $snapshot = $order->payout_configuration;
        unset($snapshot['merchant_order_no']);
        $order->forceFill(['payout_configuration' => $snapshot])->save();
        $previousPayout = $order->payout_number;
        Http::fake([$config['create'] => Http::failedConnection()])->preventStrayRequests();
        $delivery->process($order->task->id);
        $this->assertSame('unresolved', $order->refresh()->status);

        $channel->update(['configuration' => array_replace($config, ['secret' => 'rotated-secret'])]);
        $missing = ['success' => false, 'errorCode' => 'BIZ_ERROR', 'subErrorCode' => 'MERCHANT_ORDER_NOT_EXISTS'];
        Http::fake([
            $config['query'] => Http::sequence()->push(['success' => false, 'errorCode' => 'BIZ_ERROR', 'subErrorCode' => 'WRONG_SIGN'])->push($missing),
            $config['balance'] => Http::response(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 400]]]),
            $config['create'] => Http::response(['success' => true, 'data' => ['orderNo' => 'new-reference']]),
        ])->preventStrayRequests();

        $unknownEvent = DB::table('pix_events')->where('pix_withdrawal_id', $order->id)->where('event', 'result_unknown');
        $recordedAt = $unknownEvent->value('created_at');
        $unknownEvent->update(['created_at' => $order->task->send_started_at->copy()->addMinutes(PixDelivery::SEND_LEASE_MINUTES)]);
        try {
            $withdrawals->cancelUnacceptedU2cPayout($order, $operator);
            $this->fail('A recovered send lease must block cancellation.');
        } catch (ValidationException) {
            $this->assertSame('unresolved', $order->refresh()->status);
            Http::assertNothingSent();
        }
        $unknownEvent->update(['created_at' => $recordedAt]);
        try {
            $withdrawals->cancelUnacceptedU2cPayout($order, $operator);
            $this->fail('An authentication failure must block cancellation.');
        } catch (ValidationException) {
            $this->assertSame('unresolved', $order->refresh()->status);
        }
        $operator->roles()->firstOrFail()->update(['permissions' => ['pix.view', 'pix.review']]);
        $this->actingAs($operator, 'web');
        Livewire::test(ListPixPayouts::class)->assertTableActionVisible('cancel_unaccepted_payout', $order)
            ->callTableAction('cancel_unaccepted_payout', $order)->assertHasNoTableActionErrors();
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertNull($order->payout_number);
        $this->assertNull($order->task);
        $this->assertSame(400, $order->member->held_balance_cents);
        $this->assertDatabaseHas('pix_events', ['pix_withdrawal_id' => $order->id, 'event' => 'u2cpay_attempt_cancelled',
            'payout_number' => $previousPayout]);
        Http::assertSent(function (Request $request) use ($config, $order): bool {
            $fields = ['merchantId' => 'fixture-merchant', 'merchantOrderNo' => $order->order_number];

            return $request->url() === $config['query'] && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && $request->data() === $fields + ['sign' => ExternalPixChannel::signature($fields, 'rotated-secret')];
        });
        Http::assertNotSent(fn (Request $request) => $request->url() === $config['create']);

        $withdrawals->approve($order, $operator, 'provider:'.$channel->id);
        $order->refresh();
        $this->assertNotSame($previousPayout, $order->payout_number);
        $this->assertSame(400, $order->member->held_balance_cents);
        $delivery->process($order->task->id);
        $callback = ['merchantId' => 'fixture-merchant', 'merchantOrderNo' => $order->order_number,
            'orderNo' => 'new-reference', 'status' => 'SUCCESS', 'currency' => 'BRL', 'amount' => 400];
        $url = '/api/v1/pix/provider-callback/'.$channel->id;
        $post = fn (array $fields) => $this->call('POST', $url, [], [], [],
            ['REMOTE_ADDR' => '192.0.2.30', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($fields + ['sign' => ExternalPixChannel::signature($fields, 'rotated-secret')]));
        $post($callback)->assertStatus(400);
        $callback['merchantOrderNo'] = $order->payout_number;
        $post($callback)->assertOk();
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame(0, $order->member->held_balance_cents);
    }

    public function test_winwinpay_submits_a_signed_form_and_accepts_only_a_matching_signed_callback(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('winwinpay');
        $number = str_replace('-', '', $order->order_number);
        $identity = ['mch_id' => 'fixture-merchant', 'out_trade_no' => $number, 'trade_no' => '2926736325558566'];
        $balance = ['result_code' => 'SUCCESS', 'mch_id' => 'fixture-merchant', 'currency' => 'brl',
            'wallet' => 'A', 'available_balance' => '4.0099'];
        $result = $identity + ['result_code' => 'SUCCESS', 'trade_status' => '1', 'total_fee' => '4.00',
            'currency' => 'brl', 'wallet' => 'A', 'bank_code' => 'PIX', 'present' => '0', 'result_msg' => 'Pagamento concluído + PIX'];
        Http::fake([
            $config['balance'] => Http::response($this->winwinSigned($balance)),
            $config['create'] => Http::response($this->winwinSigned($identity + ['result_code' => 'SUCCESS'])),
        ])->preventStrayRequests();

        $this->assertSame(400, app(ExternalPixChannel::class)->balance($config));
        app(PixWithdrawals::class)->approve($order, $operator, 'provider:'.$channel->id);
        app(PixDelivery::class)->process($order->task->id);
        $this->assertSame('processing', $order->refresh()->status);
        Http::assertSent(function (Request $request) use ($config, $number, $order): bool {
            $fields = $request->data();

            return $request->url() === $config['create'] && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
                && ($fields['bank_no'] ?? null) === $order->cpf_snapshot && $fields['province'] === $order->cpf_snapshot
                && $fields['bank_name'] === 'Nome De Teste' && $fields['card_type'] === 'CPF'
                && $fields['out_trade_no'] === $number && $fields['total_fee'] === '4.00'
                && $fields['sign'] === $this->winwinSigned(array_diff_key($fields, ['sign' => true]))['sign'];
        });

        $url = '/api/v1/pix/provider-callback/'.$channel->id;
        $callback = fn (array $data, string $ip = '192.0.2.30') => $this->call('POST', $url, [], [], [],
            ['REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($data));
        $callback($this->winwinSigned($result), '192.0.2.31')->assertForbidden();
        $callback(array_replace($this->winwinSigned($result), ['present' => '1']))->assertForbidden();
        $callback($this->winwinSigned(array_replace($result, ['total_fee' => '4.01'])))->assertStatus(400);
        $callback($this->winwinSigned(array_replace($result, ['trade_no' => 'other'])))->assertStatus(400);
        $this->assertSame(400, $order->member->held_balance_cents);
        $callback($this->winwinSigned($result))->assertOk()->assertContent('SUCCESS');
        $callback($this->winwinSigned($result))->assertOk();
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame(0, $order->member->held_balance_cents);
    }

    public function test_winwinpay_queries_after_a_timeout_without_submitting_again(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('winwinpay');
        $result = ['result_code' => 'SUCCESS', 'mch_id' => 'fixture-merchant',
            'out_trade_no' => str_replace('-', '', $order->order_number), 'trade_no' => '2926736325558566',
            'trade_status' => 2, 'total_fee' => 4.0, 'currency' => 'brl', 'wallet' => 'A', 'bank_code' => 'PIX'];
        Http::fake([
            $config['balance'] => Http::response([], 503),
            $config['create'] => Http::failedConnection(),
            $config['query'] => Http::sequence()
                ->push($this->winwinSigned(array_replace($result, ['trade_status' => 3])))
                ->push($this->winwinSigned($result)),
        ])->preventStrayRequests();
        app(PixWithdrawals::class)->approve($order, $operator, 'provider:'.$channel->id);
        $delivery = app(PixDelivery::class);
        $delivery->process($order->task->id);
        $this->assertSame('unresolved', $order->refresh()->status);
        $this->travel(6)->minutes();
        $delivery->process($order->task->id);
        $this->assertSame('processing', $order->refresh()->status);
        $this->assertSame($result['trade_no'], $order->channel_reference);
        $this->travel(6)->minutes();
        $delivery->process($order->task->id);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $config['create']));
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(1000, $order->member->available_balance_cents);
    }

    private function winwinSigned(array $fields): array
    {
        ksort($fields, SORT_STRING);
        $message = implode('&', array_map(fn ($key, $value) => $key.'='.$value, array_keys($fields), $fields));

        return $fields + ['sign' => strtoupper(md5($message.'&key=fixture-secret'))];
    }

    public function test_confirmation_blocks_known_insufficiency_and_proceeds_when_balance_is_unavailable(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('u2cpay');
        $subject = app(PixWithdrawals::class);
        $choice = 'provider:'.$channel->id;
        Http::fake([$config['balance'] => Http::sequence()
            ->push(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 399]]])
            ->pushStatus(503)])->preventStrayRequests();

        try {
            $subject->approve($order, $operator, $choice, 'Nome De Teste');
            $this->fail('A known insufficient balance must block approval.');
        } catch (ValidationException $exception) {
            $this->assertSame(['三方可用余额不足'], $exception->errors()['channel']);
        }
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertNull($order->task);
        $this->assertSame(400, $order->member->held_balance_cents);

        $subject->approve($order, $operator, $choice, 'Nome De Teste');
        $this->assertSame('processing', $order->refresh()->status);
        $this->assertNotNull($order->task);
        $this->assertNotNull($order->payout_number);
        Http::assertSentCount(2);
    }

    public function test_signed_and_allowlisted_callback_is_idempotent_and_preserves_the_approved_settings(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('u2cpay');
        Http::fake([$config['balance'] => Http::response([])]);
        app(PixWithdrawals::class)->approve($order, $operator, 'provider:'.$channel->id, 'Nome De Teste');
        $order->task()->update(['send_started_at' => now()]);
        $channel->update(['configuration' => array_replace($config, ['secret' => 'new-secret'])]);
        $data = ['merchantId' => 'fixture-merchant', 'merchantOrderNo' => $order->refresh()->payout_number,
            'orderNo' => 'provider-ref', 'status' => 'FAILED', 'currency' => 'BRL', 'amount' => 400,
            'errorMsg' => ' Provider declined the payment '];
        $data['sign'] = ExternalPixChannel::signature($data, 'fixture-secret');
        $url = '/api/v1/pix/provider-callback/'.$channel->id;
        $post = fn (array $fields, string $ip = '127.0.0.1', array $headers = []) => $this->call('POST', $url, [], [], [],
            ['REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'] + $headers, http_build_query($fields));
        $post($data)->assertForbidden();
        $post($data, '127.0.0.1', ['HTTP_CF_CONNECTING_IP' => '192.0.2.30'])->assertForbidden();
        $post(array_replace($data, ['amount' => 401]), '192.0.2.30')->assertForbidden();
        $post($data, '104.16.0.1', ['HTTP_CF_CONNECTING_IP' => '192.0.2.30'])->assertOk()->assertContent('success');
        $post($data, '192.0.2.30')->assertOk();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(1000, $order->member->available_balance_cents);
        $this->assertSame(0, $order->member->held_balance_cents);
        $this->assertDatabaseCount('cash_balance_entries', 2);
    }

    public function test_configuration_form_updates_settings_without_exposing_the_stored_secret(): void
    {
        [, $operator, $channel, $config] = $this->fixture('u2cpay');
        $operator->roles()->firstOrFail()->update(['permissions' => ['pix.view', 'pix.manage-channels']]);
        $this->actingAs($operator, 'web')->get('/admin/pix-withdrawals')->assertOk();
        $page = Livewire::test(ListPixPayoutChannels::class)->mountAction(TestAction::make('configure_u2cpay')->table($channel))
            ->assertActionDataSet(['merchant' => 'fixture-merchant', 'secret' => null]);
        $this->assertStringContainsString('placeholder="********"', $page->getMountedActionModalHtml());
        $this->assertStringNotContainsString('fixture-secret', $page->getMountedActionModalHtml());
        $page->setActionData([
            'enabled' => false, 'merchant' => 'updated-merchant', 'secret' => '',
            'create' => $config['create'], 'query' => $config['query'], 'balance' => $config['balance'],
            'callback_ips' => "192.0.2.45\n192.0.2.46", 'min_cents' => 100, 'max_cents' => 1500,
        ])->callMountedAction()->assertHasNoActionErrors();
        $this->assertFalse($channel->refresh()->enabled);
        $this->assertSame('updated-merchant', $channel->configuration['merchant']);
        $this->assertSame('fixture-secret', $channel->configuration['secret']);
        $this->assertSame(['192.0.2.45', '192.0.2.46'], $channel->configuration['callback_ips']);
        $this->assertStringNotContainsString('fixture-secret', (string) DB::table('pix_payout_channels')->where('id', $channel->id)->value('configuration'));
    }

    public function test_both_supported_channels_are_listed_before_configuration(): void
    {
        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => 'Pix channels', 'permissions' => ['pix.manage-channels']]));
        $this->actingAs($operator, 'web')->get('/admin/pix-payout-channels')->assertOk()->assertSee('U2Cpay')->assertSee('4zpay');

        $channels = PixPayoutChannel::query()->whereIn('driver', ['u2cpay', '4zpay'])->get();
        $this->assertCount(2, $channels);
        foreach ($channels as $channel) {
            $this->assertFalse($channel->enabled);
            $this->assertNull($channel->configuration);
        }
        Livewire::test(ListPixPayoutChannels::class)->assertCanSeeTableRecords($channels)
            ->assertTableActionVisible('configure_u2cpay', $channels->firstWhere('driver', 'u2cpay'))
            ->assertTableActionVisible('configure_4zpay', $channels->firstWhere('driver', '4zpay'));
    }

    public function test_channel_list_only_updates_balance_after_the_row_action(): void
    {
        [, $operator, $channel, $config] = $this->fixture('u2cpay');
        $operator->roles()->firstOrFail()->update(['permissions' => ['pix.view', 'pix.manage-channels']]);
        $this->actingAs($operator, 'web');
        Http::fake([$config['balance'] => Http::sequence()
            ->push(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 1250]]])
            ->pushStatus(503)])->preventStrayRequests();

        $page = Livewire::test(ListPixPayoutChannels::class)->assertCanSeeTableRecords([$channel]);
        Http::assertNothingSent();
        $page->callTableAction('refresh_balance', $channel)->assertHasNoTableActionErrors();
        $this->assertSame(1250, $channel->refresh()->last_balance_cents);
        $this->assertNotNull($channel->last_balance_at);
        $page->callTableAction('refresh_balance', $channel)->assertHasNoTableActionErrors();
        $this->assertSame(1250, $channel->refresh()->last_balance_cents);
        $this->assertTrue($channel->last_balance_failed);
    }

    public function test_review_form_loads_the_selected_channels_balance_and_links_the_separate_payout(): void
    {
        [$order, $operator, $channel, $config] = $this->fixture('u2cpay');
        $operator->roles()->firstOrFail()->update(['permissions' => ['pix.view', 'pix.review']]);
        $this->actingAs($operator, 'web');
        Http::fake([$config['balance'] => Http::response(['success' => true, 'data' => [['currency' => 'BRL', 'balance' => 750]]])])
            ->preventStrayRequests();

        $page = Livewire::test(ListPixWithdrawals::class)->mountAction(TestAction::make('approve')->table($order));
        Http::assertNothingSent();
        $page->set('mountedActions.0.data.channel', 'provider:'.$channel->id);
        Http::assertSentCount(1);
        $page->assertSet('mountedActions.0.data.preview_balance_cents', 750);
        $this->assertStringContainsString('R$ 7.50', $page->getMountedActionModalHtml());
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('processing', $order->refresh()->status);
        Http::assertSentCount(2);
        $this->get(PixPayoutResource::getUrl('index', ['search' => $order->order_number]))
            ->assertOk()->assertSee($order->payout_number)->assertSee($order->order_number);
    }

    private function fixture(string $driver): array
    {
        config(['services.pix.driver' => 'disabled']);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $member->forceFill(['pix_cpf' => '52998224725', 'pix_recipient_name' => 'Nome De Teste', 'available_balance_cents' => 1000])->save();
        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => 'Pix reviewer', 'permissions' => ['pix.review']]));
        $id = $this->actingAsPaymentMember($member)->withSession(['member_session_version' => 0])
            ->postPaymentJson('/api/v1/cash-wallet/withdrawals', ['request_id' => (string) Str::uuid(), 'amount_cents' => 400])
            ->assertCreated()->json('data.id');
        $definition = ExternalPixChannel::PROVIDERS[$driver];
        $config = ExternalPixChannel::validateConfiguration([
            'driver' => $driver, 'merchant' => 'fixture-merchant', 'secret' => 'fixture-secret',
            'callback_ips' => ['192.0.2.30'], 'min_cents' => 100, 'max_cents' => 1000,
            'create' => 'https://'.$definition['host'].$definition['create'],
            'query' => 'https://'.$definition['host'].$definition['query'],
            'balance' => 'https://'.$definition['host'].$definition['balance'],
        ]);
        $channel = PixPayoutChannel::updateOrCreate(['driver' => $driver], ['name' => $definition['label'], 'enabled' => true, 'configuration' => $config]);

        return [PixWithdrawal::findOrFail($id), $operator, $channel, $config];
    }
}
