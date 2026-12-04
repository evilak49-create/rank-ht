<?php

namespace Tests\Feature;

use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\PixWithdrawalResource\Pages\ListPixWithdrawals;
use App\Filament\Resources\RedPacketRoundResource\Pages\ListRedPacketRounds;
use App\Jobs\DeliverPixWithdrawal;
use App\Models\AdminRole;
use App\Models\Member;
use App\Models\PixPayoutChannel;
use App\Models\PixWithdrawal;
use App\Models\Platform;
use App\Models\PlatformBinding;
use App\Models\RedPacketInvite;
use App\Models\RedPacketRule;
use App\Models\SiteDomain;
use App\Models\User;
use App\RedPackets\InvitationRewards;
use App\RedPackets\PixChannel;
use App\RedPackets\PixDelivery;
use App\RedPackets\PixResult;
use App\RedPackets\PixWithdrawals;
use App\RedPackets\RedPackets;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class RedPacketTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_eligible_invitees_unlock_invitation_claims_while_daily_claims_stay_available(): void
    {
        $owner = Member::create(['phone' => '11900000990', 'password' => 'member-password'])->refresh();
        $invitee = Member::create(['phone' => '11900000991', 'password' => 'member-password']);
        $packets = app(RedPackets::class);
        app(InvitationRewards::class)->register($invitee, $packets->inviteCode($owner));
        $packets->open($owner, (string) Str::uuid());
        $this->actingAs($owner, 'member')->withSession(['member_session_version' => 0]);

        $this->getJson('/api/v1/red-packets')->assertJsonPath('data.claims.pending_invites', 0);
        $this->getJson('/api/v1/red-packets/invites')->assertJsonPath('data.0.eligible', false);
        $this->postJson('/api/v1/red-packets/claim/invite', ['request_id' => (string) Str::uuid()])->assertConflict();
        $this->postJson('/api/v1/red-packets/claim/daily', ['request_id' => (string) Str::uuid()])->assertOk();

        $binding = $this->inviteBinding($invitee);
        $this->inviteDeposit($binding, 'before-binding', $binding->created_at->copy()->subSecond());
        $this->getJson('/api/v1/red-packets')->assertJsonPath('data.claims.pending_invites', 0);
        $operator = $this->operator(['red-packets.manage']);
        $packets->saveInviteRequirements(['binding'], $operator);
        $this->getJson('/api/v1/red-packets')->assertJsonPath('data.claims.pending_invites', 1);
        $packets->saveInviteRequirements(['deposit'], $operator);
        $this->getJson('/api/v1/red-packets')->assertJsonPath('data.claims.pending_invites', 0);
        $this->inviteDeposit($binding);
        $this->getJson('/api/v1/red-packets/invites')->assertJsonPath('data.0.eligible', true);
        $packets->saveInviteRequirements(['binding', 'deposit'], $operator);
        $this->postJson('/api/v1/red-packets/claim/invite', ['request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.claims.pending_invites', 0);
    }

    public function test_invitation_url_prefers_channel_domains_then_configured_install_domains(): void
    {
        $member = Member::create(['phone' => '11900000970', 'password' => 'member-password'])->refresh();
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $path = '/#i/'.$member->id;

        SiteDomain::query()->delete();
        $this->getJson('/api/v1/red-packets')->assertOk()->assertJsonPath('data.invite_url', $path)
            ->assertJsonPath('data.invite_code', (string) $member->id);
        $this->assertNull($member->fresh()->invite_code);

        SiteDomain::create(['host' => 'install.example.test', 'purpose' => SiteDomain::PWA]);
        $this->getJson('/api/v1/red-packets')->assertOk()
            ->assertJsonPath('data.invite_url', 'https://install.example.test'.$path);

        SiteDomain::create(['host' => 'share-one.example.test', 'purpose' => SiteDomain::CHANNEL]);
        $this->getJson('/api/v1/red-packets')->assertOk()
            ->assertJsonPath('data.invite_url', 'https://share-one.example.test'.$path);

        SiteDomain::create(['host' => 'share-two.example.test', 'purpose' => SiteDomain::CHANNEL]);
        $url = $this->getJson('/api/v1/red-packets')->assertOk()->json('data.invite_url');
        $this->assertContains($url, ['https://share-one.example.test'.$path, 'https://share-two.example.test'.$path]);
    }

    public function test_member_table_counts_direct_invitations_and_uses_the_current_reward_conditions(): void
    {
        $owner = Member::create(['phone' => '11900000971', 'password' => 'member-password']);
        $invitees = [];
        foreach (range(72, 76) as $suffix) {
            $invitees[] = Member::create(['phone' => '119000009'.$suffix, 'password' => 'member-password']);
        }
        [$qualified, $bindingOnly, $registered, $settled, $indirect] = $invitees;
        foreach ([$qualified, $bindingOnly, $registered, $settled] as $invitee) {
            RedPacketInvite::create(['inviter_id' => $owner->id, 'invitee_id' => $invitee->id]);
        }
        RedPacketInvite::create(['inviter_id' => $qualified->id, 'invitee_id' => $indirect->id]);
        RedPacketInvite::where('invitee_id', $settled->id)->update(['settled_at' => now()]);
        $this->inviteDeposit($this->inviteBinding($qualified));
        $this->inviteBinding($bindingOnly);

        $operator = $this->operator(['members.view', 'red-packets.manage']);
        $this->actingAs($operator, 'web')->get('/admin/members')->assertOk();
        Livewire::test(ListMembers::class)
            ->assertTableColumnStateSet('invite_counts', '4 / 2', $owner)
            ->assertTableColumnStateSet('invite_counts', '0 / 0', $registered);
        app(RedPackets::class)->saveInviteRequirements(['binding'], $operator);
        Livewire::test(ListMembers::class)->assertTableColumnStateSet('invite_counts', '4 / 3', $owner);
    }

    private function inviteBinding(Member $member): PlatformBinding
    {
        $platform = Platform::firstOrCreate(['name' => 'Invite deposit platform'], ['rating' => '4.0', 'promotion_url' => 'https://example.com']);
        $binding = $member->platformBindings()->create([
            'platform_id' => $platform->id, 'platform_account_id' => 'invite-'.$member->id, 'query_phone' => $member->phone,
            'baseline_deposit_cents' => 0, 'baseline_valid_bet_cents' => 0, 'baseline_observed_at' => now()->subDays(2),
        ]);
        $binding->forceFill(['created_at' => now()->subDays(2)])->save();

        return $binding;
    }

    private function inviteDeposit(PlatformBinding $binding, string $reference = 'qualifying', ?\DateTimeInterface $time = null): void
    {
        DB::table('platform_recharges')->insert([
            'platform_binding_id' => $binding->id, 'network' => 'wg', 'external_id' => $reference,
            'amount_cents' => 100, 'recharged_at' => $time ?? now()->subDay(),
        ]);
    }

    public function test_daily_reward_uses_the_configured_range_and_business_day(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 02:59:50 UTC'));
        $operator = $this->operator(['red-packets.manage']);
        app(RedPackets::class)->saveDailyRange(['minimum' => '0.19', 'maximum' => '0.19'], $operator);
        $member = Member::create(['phone' => '11900000992', 'password' => 'member-password'])->refresh();
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $base = app(RedPackets::class)->open($member, (string) Str::uuid())->balance_cents;
        $first = ['request_id' => (string) Str::uuid()];

        $this->getJson('/api/v1/red-packets')->assertOk()->assertJsonPath('data.claims.daily.reward_cents', null);
        $this->postJson('/api/v1/red-packets/claim/daily', $first)->assertOk()
            ->assertJsonPath('data.reward_cents', 19)->assertJsonPath('data.round.balance_cents', $base + 19);
        $this->postJson('/api/v1/red-packets/claim/daily', $first)->assertOk()->assertJsonPath('data.reward_cents', 19);
        $this->postJson('/api/v1/red-packets/claim/daily', ['request_id' => (string) Str::uuid()])->assertConflict();
        $this->travel(20)->seconds();
        $this->postJson('/api/v1/red-packets/claim/daily', $first)->assertOk()
            ->assertJsonPath('data.round.balance_cents', $base + 19);
        $this->postJson('/api/v1/red-packets/claim/daily', ['request_id' => (string) Str::uuid()])->assertOk()
            ->assertJsonPath('data.round.balance_cents', $base + 38);
        DB::table('red_packet_rounds')->where('member_id', $member->id)->update(['closed_at' => now()]);
        $this->postJson('/api/v1/red-packets/open', ['request_id' => (string) Str::uuid()])->assertOk();
        $this->postJson('/api/v1/red-packets/claim/daily', ['request_id' => (string) Str::uuid()])->assertConflict();
        $this->assertSame(2, DB::table('red_packet_entries')->where('kind', 'daily')->count());
    }

    public function test_red_packets_freeze_once_and_an_arrival_closes_the_original_round(): void
    {
        config(['services.pix.driver' => 'simulator']);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $this->getJson('/api/v1/red-packets/summary')->assertUnauthorized();
        $this->actingAsPaymentMember($member)->withSession(['member_session_version' => 0]);
        $this->getJson('/api/v1/red-packets/summary')->assertOk()->assertExactJson(['data' => null]);
        $this->assertNull($member->fresh()->invite_code);
        $open = ['request_id' => (string) Str::uuid()];
        $round = $this->postJson('/api/v1/red-packets/open', $open)->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(8500, $round['initial_cents']);
        $this->assertLessThanOrEqual(9500, $round['initial_cents']);
        $this->getJson('/api/v1/red-packets/summary')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => ['balance_cents' => $round['initial_cents']]]);
        $this->postJson('/api/v1/red-packets/open', $open)->assertOk()->assertJsonPath('data.id', $round['id']);

        $request = ['request_id' => (string) Str::uuid()];
        $this->putJson('/api/v1/pix-account', ['cpf' => '529.982.247-25', 'recipient_name' => 'Nome De Teste'])->assertOk()->assertJsonPath('data.masked_cpf', '***.***.***-25')
            ->assertJsonPath('data.cpf', '52998224725');
        $this->getJson('/api/v1/pix-account')->assertOk()->assertJsonPath('data.cpf', '52998224725');
        $this->postPaymentJson('/api/v1/pix-withdrawals', $request)->assertConflict();

        $invite = $this->getJson('/api/v1/red-packets')->assertOk()->json('data');
        $inviteCode = $invite['invite_code'];
        $this->assertSame((string) $member->id, $inviteCode);
        $this->assertStringEndsWith('/#i/'.$member->id, $invite['invite_url']);
        for ($index = 0; $index < 12; $index++) {
            $invitee = Member::create(['phone' => (string) (11912345000 + $index), 'password' => 'member-password']);
            app(InvitationRewards::class)->register($invitee, $inviteCode);
            $this->inviteDeposit($this->inviteBinding($invitee));
        }
        $this->getJson('/api/v1/red-packets')->assertOk()->assertJsonPath('data.claims.pending_invites', 12)
            ->assertJsonPath('data.round.balance_cents', $round['initial_cents']);
        for ($index = 0; $index < 12; $index++) {
            $claim = ['request_id' => (string) Str::uuid()];
            $response = $this->postJson('/api/v1/red-packets/claim/invite', $claim)->assertOk();
            $this->postJson('/api/v1/red-packets/claim/invite', $claim)->assertExactJson($response->json());
            if ($response->json('data.round.remaining_cents') === 0) {
                break;
            }
        }
        $pending = DB::table('red_packet_invites')->whereNull('settled_at')->oldest('id')->first();
        $this->assertNotNull($pending);
        $latestCredit = RedPacketInvite::query()->where('red_packet_round_id', $round['id'])
            ->latest('settled_at')->latest('id')->value('reward_cents');
        $this->assertGreaterThan(0, $latestCredit);
        $this->getJson('/api/v1/red-packets')->assertOk()
            ->assertJsonPath('data.round.latest_invite_reward_cents', $latestCredit);
        $withdrawal = $this->postPaymentJson('/api/v1/pix-withdrawals', $request)->assertCreated()->assertJsonPath('data.amount_cents', 10000)->json('data.id');
        $this->postPaymentJson('/api/v1/pix-withdrawals', $request)->assertCreated()->assertJsonPath('data.id', $withdrawal);
        $this->putJson('/api/v1/pix-account', ['cpf' => '11144477735', 'recipient_name' => 'Outro Nome'])->assertOk();
        $order = PixWithdrawal::findOrFail($withdrawal);
        $this->assertSame('52998224725', $order->cpf_snapshot);

        $operator = $this->operator(['pix.review', 'pix.view']);
        app(PixWithdrawals::class)->approve($order, $operator);
        app(PixWithdrawals::class)->approve($order, $operator);
        $task = $order->task()->sole();
        Queue::fake();
        $this->artisan('pix:dispatch')->assertSuccessful();
        Queue::assertPushed(DeliverPixWithdrawal::class, fn (DeliverPixWithdrawal $job) => $job->taskId === $task->id);
        (new DeliverPixWithdrawal($task->id))->handle(app(PixDelivery::class));
        app(PixDelivery::class)->process($task->id);
        $this->getJson("/api/v1/pix-withdrawals/$withdrawal")->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.cpf', '52998224725')
            ->assertJsonPath('data.recipient_name', 'Nome De Teste');
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $round['id'], 'balance_cents' => 0, 'frozen_cents' => 0]);
        $this->assertDatabaseCount('pix_tasks', 1);
        $this->assertDatabaseCount('point_entries', 0);
        $this->getJson('/api/v1/red-packets/summary')->assertOk()->assertExactJson(['data' => null]);

        $this->postJson('/api/v1/red-packets/open', $open)->assertOk()->assertJsonPath('data.id', $round['id']);
        $nextRound = $this->postJson('/api/v1/red-packets/open', ['request_id' => (string) Str::uuid()])->assertOk()->json('data.id');
        $this->assertDatabaseCount('red_packet_rounds', 2);
        $this->assertDatabaseHas('red_packet_invites', ['id' => $pending->id, 'red_packet_round_id' => null]);
        $this->postJson('/api/v1/red-packets/claim/invite', ['request_id' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('red_packet_invites', ['id' => $pending->id, 'red_packet_round_id' => $nextRound]);
        $this->getJson('/api/v1/red-packets')->assertOk()->assertJsonPath('data.invite_code', $inviteCode);
    }

    public function test_invite_details_show_the_invitees_registration_and_the_recorded_reward_only_to_the_inviter(): void
    {
        $inviter = Member::create(['phone' => '11912345001', 'password' => 'member-password']);
        $invitee = Member::create(['phone' => '11912345002', 'password' => 'member-password']);
        $other = Member::create(['phone' => '11912345003', 'password' => 'member-password']);
        $registration = now()->subDays(2)->startOfSecond();
        $invitee->forceFill(['created_at' => $registration])->save();

        $invite = RedPacketInvite::create(['inviter_id' => $inviter->id, 'invitee_id' => $invitee->id]);
        $invite->forceFill(['reward_cents' => 139, 'settled_at' => now()])->save();
        RedPacketInvite::create(['inviter_id' => $other->id, 'invitee_id' => $inviter->id]);

        $this->actingAs($inviter, 'member')->withSession(['member_session_version' => 0]);
        $this->getJson('/api/v1/red-packets/invites')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invitee_phone', $invitee->phone)
            ->assertJsonPath('data.0.registered_at', $registration->toJSON())
            ->assertJsonPath('data.0.reward_cents', 139);

        $date = $registration->copy()->setTimezone('America/Sao_Paulo')->toDateString();
        $this->getJson('/api/v1/red-packets/invites?date_from='.$date.'&date_to='.$date)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $invite->id);
        $this->getJson('/api/v1/red-packets/invites?date_from='.$registration->copy()->setTimezone('America/Sao_Paulo')->addDay()->toDateString())
            ->assertOk()->assertJsonPath('total', 0);

        Auth::forgetGuards();
        $this->actingAs($other, 'member')->withSession(['member_session_version' => 0]);
        $this->getJson('/api/v1/red-packets/invites')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invitee_phone', $inviter->phone)
            ->assertJsonPath('data.0.settled_at', null);
    }

    public function test_timeout_only_queries_and_a_signed_failure_releases_once(): void
    {
        $key = str_repeat('k', 32);
        config(['services.pix.driver' => 'simulator', 'services.pix.simulator_callback_key' => $key]);
        $channel = Mockery::mock(PixChannel::class);
        $channel->shouldReceive('isAvailable')->andReturnTrue();
        $channel->shouldReceive('send')->once()->andThrow(new \RuntimeException('timeout'));
        $channel->shouldReceive('lookup')->once()->andReturn(new PixResult('unknown'));
        $this->app->instance(PixChannel::class, $channel);
        [$member, $order] = $this->readyOrder();
        $operator = $this->operator(['pix.review', 'pix.view', 'pix.resume']);
        $withdrawals = app(PixWithdrawals::class);
        $withdrawals->approve($order, $operator);
        $task = $order->task()->sole();

        $member->changeDisabledStatus(true);
        app(PixDelivery::class)->process($task->id);
        $this->assertNotNull($task->refresh()->paused_at);
        $this->assertNull($task->send_started_at);
        $member->changeDisabledStatus(false);
        $withdrawals->resume($order, $operator);
        app(PixDelivery::class)->process($task->id);
        $this->assertSame('unresolved', $order->refresh()->status);
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $order->red_packet_round_id, 'frozen_cents' => 10000]);

        // In-flight orders are still reconciled after the member is disabled.
        $member->changeDisabledStatus(true);
        $this->travel(6)->minutes();
        app(PixDelivery::class)->process($task->id);

        $payload = ['order_number' => $order->order_number, 'status' => 'failed'];
        $time = (string) now()->timestamp;
        $signature = hash_hmac('sha256', $time.'.'.json_encode($payload), $key);
        $callback = '/api/v1/pix/simulator-callback';
        $this->postJson($callback, $payload, ['X-Pix-Timestamp' => $time, 'X-Pix-Signature' => str_repeat('0', 64)])
            ->assertForbidden();
        $headers = ['X-Pix-Timestamp' => $time, 'X-Pix-Signature' => $signature];
        $this->postJson($callback, $payload, $headers)->assertNoContent();
        $this->postJson($callback, $payload, $headers)->assertNoContent();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertDatabaseHas('red_packet_rounds', [
            'id' => $order->red_packet_round_id, 'balance_cents' => 10000, 'frozen_cents' => 0, 'closed_at' => null,
        ]);
        $this->assertSame(1, DB::table('red_packet_entries')->where('pix_withdrawal_id', $order->id)->where('kind', 'released')->count());
    }

    public function test_admin_permissions_and_threshold_versions_apply_to_real_panel_actions(): void
    {
        config(['services.pix.driver' => 'simulator']);
        [, $order] = $this->readyOrder();
        $operator = $this->operator(['red-packets.view', 'pix.view']);
        $this->actingAs($operator, 'web');
        $this->get('/admin/red-packet-rounds')->assertOk();
        $this->get('/admin/red-packet-invites')->assertOk();
        $this->get('/admin/pix-withdrawals')->assertOk()->assertDontSee('52998224725');

        $reject = TestAction::make('reject')->table($order);
        Livewire::test(ListPixWithdrawals::class)->assertActionHidden($reject);
        Livewire::test(ListRedPacketRounds::class)->assertActionHidden('configure_threshold');
        Livewire::test(ListRedPacketRounds::class)->assertActionHidden('configure_daily_range');
        Livewire::test(ListRedPacketRounds::class)->assertActionHidden('configure_invite_requirements');
        Livewire::test(ListRedPacketRounds::class)->assertActionHidden('configure_invite_message');
        $operator->roles()->attach(AdminRole::create(['name' => '审批管理', 'permissions' => ['pix.review', 'red-packets.manage']]));
        $this->get('/admin/pix-withdrawals')->assertOk()->assertSee('52998224725')
            ->assertSee('审核订单')->assertSee('处理记录')->assertDontSee('查看完整 CPF');
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_daily_range', ['minimum' => '0.28', 'maximum' => '0.12'])
            ->assertHasActionErrors(['maximum']);
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_daily_range', ['minimum' => '0.12', 'maximum' => '0.28'])
            ->assertHasNoActionErrors();
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_invite_requirements', ['requirements' => []])
            ->assertHasActionErrors(['requirements']);
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_invite_requirements', ['requirements' => ['deposit']])
            ->assertHasNoActionErrors();
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_threshold', ['threshold' => '125.50'])->assertHasNoActionErrors();
        $this->assertDatabaseHas('red_packet_rules', ['threshold_cents' => 12550, 'daily_min_cents' => 12, 'daily_max_cents' => 28]);
        $this->assertSame(['deposit'], RedPacketRule::query()->latest('id')->firstOrFail()->inviteRequirements());
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $order->red_packet_round_id, 'threshold_cents' => 10000]);
        $new = Member::create(['phone' => '11900000555', 'password' => 'member-password']);
        $this->assertSame(12550, app(RedPackets::class)->open($new->refresh(), (string) Str::uuid())->threshold_cents);
        Livewire::test(ListPixWithdrawals::class)->callAction($reject, ['reason' => '核对未通过'])->assertHasNoActionErrors();
        $this->assertSame('rejected', $order->refresh()->status);
        $this->assertTrue($order->rejection_deducted);
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $order->red_packet_round_id, 'balance_cents' => 0, 'frozen_cents' => 0]);
        $this->assertDatabaseHas('red_packet_entries', ['pix_withdrawal_id' => $order->id, 'kind' => 'rejected']);
        $this->assertDatabaseHas('pix_events', ['pix_withdrawal_id' => $order->id, 'event' => 'rejected_deducted']);
        $history = Livewire::test(ListPixWithdrawals::class)->mountAction(TestAction::make('history')->table($order))
            ->getMountedActionModalHtml();
        $this->assertStringContainsString('审核拒绝并扣款', $history);
        $this->assertStringContainsString('拒绝原因 核对未通过', $history);
    }

    public function test_cancelling_a_red_packet_withdrawal_releases_its_hold_once(): void
    {
        config(['services.pix.driver' => 'simulator']);
        [, $order] = $this->readyOrder();
        $operator = $this->operator(['pix.view', 'pix.review']);
        $this->actingAs($operator, 'web');
        Livewire::test(ListPixWithdrawals::class)->callAction(TestAction::make('cancel')->table($order))
            ->assertHasNoActionErrors();
        app(PixWithdrawals::class)->cancel($order, $operator);
        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertDatabaseHas('red_packet_rounds', [
            'id' => $order->red_packet_round_id, 'balance_cents' => 10000, 'frozen_cents' => 0, 'closed_at' => null,
        ]);
        $this->assertSame(1, DB::table('red_packet_entries')->where('pix_withdrawal_id', $order->id)->where('kind', 'released')->count());
        $this->assertDatabaseHas('pix_events', ['pix_withdrawal_id' => $order->id, 'event' => 'cancelled']);
    }

    public function test_verified_invitation_registration_and_the_ten_cent_boundary(): void
    {
        $owner = Member::create(['phone' => '11900000555', 'password' => 'member-password'])->refresh();
        $packets = app(RedPackets::class);
        $code = $packets->inviteCode($owner);
        $round = $packets->open($owner, (string) Str::uuid());
        $round->forceFill(['balance_cents' => 9990])->save();
        Log::spy();
        $this->postJson('/api/v1/auth/sms-code', ['phone' => '11912345678', 'purpose' => 'register'])->assertAccepted();
        $sms = null;
        Log::shouldHaveReceived('debug')->once()->withArgs(function (string $message, array $context) use (&$sms): bool {
            $sms = $context['code'] ?? null;

            return $message === 'Local SMS simulation' && is_string($sms);
        });
        $payload = ['phone' => '11912345678', 'password' => 'member-password', 'code' => $sms];
        $this->postJson('/api/v1/auth/register', $payload + ['invite_code' => str_repeat('a', 32)])
            ->assertUnprocessable()->assertJsonValidationErrors('invite_code');
        $this->postJson('/api/v1/auth/register', $payload + ['invite_code' => '9999999999999999999'])
            ->assertUnprocessable()->assertJsonValidationErrors('invite_code');
        $memberId = $this->postJson('/api/v1/auth/register', $payload + ['invite_code' => (string) $owner->id])
            ->assertCreated()->json('id');
        $invitee = Member::findOrFail($memberId);
        app(InvitationRewards::class)->register($invitee, $code);
        $this->inviteDeposit($this->inviteBinding($invitee));
        $this->assertDatabaseHas('red_packet_invites', ['inviter_id' => $owner->id, 'invitee_id' => $memberId, 'settled_at' => null]);
        Auth::forgetGuards();
        $this->actingAs($owner, 'member')->withSession(['member_session_version' => 0]);
        $this->postJson('/api/v1/red-packets/claim/invite', ['request_id' => (string) Str::uuid()])->assertOk();
        $first = (int) DB::table('red_packet_invites')->where('invitee_id', $memberId)->value('reward_cents');
        $this->assertGreaterThanOrEqual(5, $first);
        $this->assertLessThanOrEqual(7, $first);
        $next = Member::create(['phone' => '11900000666', 'password' => 'member-password']);
        app(InvitationRewards::class)->register($next, $code);
        $this->inviteDeposit($this->inviteBinding($next));
        $this->postJson('/api/v1/red-packets/claim/invite', ['request_id' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('red_packet_invites', ['invitee_id' => $next->id, 'reward_cents' => 10 - $first]);
        $this->assertSame(10000, $round->refresh()->balance_cents);
        $this->assertDatabaseCount('red_packet_invites', 2);
    }

    public function test_activity_copy_can_be_edited_and_public_rules_keep_only_supported_markup(): void
    {
        $member = Member::create(['phone' => '11900000555', 'password' => 'member-password'])->refresh();
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $round = app(RedPackets::class)->open($member, (string) Str::uuid());
        $this->getJson('/api/v1/red-packets')->assertOk()
            ->assertJsonPath('data.page_copy.opening_title', '现金红包');

        $operator = $this->operator(['red-packets.manage']);
        $this->actingAs($operator, 'web');
        $message = "Venha participar do QVIP!
Use o meu convite.";
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_invite_message', ['message' => $message])
            ->assertHasNoActionErrors();
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_page_copy', [
            'opening_title' => '好友红包活动', 'opening_description' => '邀请好友累积奖励。',
            'open_label' => '打开红包', 'balance_title' => '本轮累计', 'invite_label' => '邀请伙伴',
            'rules_title' => '参与说明',
            'rules_html' => '<h2>领取步骤</h2><ul><li><strong>邀请好友</strong></li></ul><iframe>去除内容</iframe>',
        ])->assertHasNoActionErrors();
        Livewire::test(ListRedPacketRounds::class)->callAction('configure_threshold', ['threshold' => '125.50'])->assertHasNoActionErrors();

        $this->actingAs($member, 'member');
        $response = $this->getJson('/api/v1/red-packets')->assertOk()
            ->assertJsonPath('data.page_copy.opening_title', '好友红包活动')
            ->assertJsonPath('data.page_copy.invite_message', $message)
            ->assertJsonPath('data.page_copy.rules_title', '参与说明')
            ->assertJsonPath('data.round.id', $round->id)
            ->assertJsonPath('data.round.threshold_cents', 10000);
        $rules = $response->json('data.page_copy.rules_html');
        $this->assertStringContainsString('<strong>邀请好友</strong>', $rules);
        $this->assertStringNotContainsString('<iframe', $rules);
        $new = Member::create(['phone' => '11900000666', 'password' => 'member-password']);
        $this->assertSame(12550, app(RedPackets::class)->open($new->refresh(), (string) Str::uuid())->threshold_cents);
    }

    public function test_production_disables_the_simulator(): void
    {
        config(['services.pix.driver' => 'simulator', 'services.pix.simulator_callback_key' => str_repeat('k', 32)]);
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password']);
        $this->actingAsPaymentMember($member)->withSession(['member_session_version' => 0, '_token' => 'test-csrf-token']);
        $this->app->instance('env', 'production');
        $this->postPaymentJson('/api/v1/pix-withdrawals', ['request_id' => (string) Str::uuid(), '_token' => 'test-csrf-token'])
            ->assertServiceUnavailable();
        $this->postJson('/api/v1/pix/simulator-callback')->assertNotFound();
        $this->assertDatabaseEmpty('pix_withdrawals');
    }

    public function test_a_legacy_manual_channel_can_settle_a_red_packet_after_the_channel_is_disabled(): void
    {
        config(['services.pix.driver' => 'simulator']);
        $provider = PixPayoutChannel::create(['name' => 'Pix 人工渠道', 'enabled' => true]);
        [, $order] = $this->readyOrder();
        config(['services.pix.driver' => 'disabled']);
        $operator = $this->operator(['pix.review']);
        $withdrawals = app(PixWithdrawals::class);
        $withdrawals->approve($order, $operator, 'provider:'.$provider->id);
        $provider->update(['enabled' => false]);
        $this->assertSame('processing', $order->refresh()->status);
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $order->red_packet_round_id, 'frozen_cents' => 10000]);
        $this->assertDatabaseEmpty('pix_tasks');

        $withdrawals->confirmManualTransfer($order, $operator, 'PIX-ORDER-001');
        $withdrawals->confirmManualTransfer($order, $operator, 'PIX-ORDER-001');
        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame('PIX-ORDER-001', $order->channel_reference);
        $this->assertSame($provider->id, $order->payout_channel_id);
        $this->assertDatabaseHas('red_packet_rounds', ['id' => $order->red_packet_round_id, 'balance_cents' => 0, 'frozen_cents' => 0]);
        $this->assertSame(1, DB::table('pix_events')->where('pix_withdrawal_id', $order->id)->where('event', 'paid_manually')->count());
    }

    private function readyOrder(): array
    {
        $member = Member::create(['phone' => '11912345678', 'password' => 'member-password'])->refresh();
        $packets = app(RedPackets::class);
        $round = $packets->open($member, (string) Str::uuid());
        $round->forceFill(['balance_cents' => 10000])->save();
        $packets->savePixAccount($member, '52998224725', 'Nome De Teste');

        return [$member, app(PixWithdrawals::class)->submit($member, (string) Str::uuid())];
    }

    private function operator(array $permissions): User
    {
        $user = User::factory()->create();
        $user->forceFill(['panel_enabled' => true])->save();
        $user->roles()->attach(AdminRole::create(['name' => 'Pix 财务', 'permissions' => $permissions]));

        return $user;
    }
}
