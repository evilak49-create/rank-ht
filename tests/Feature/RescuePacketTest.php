<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\RescuePacket;
use App\Points\RescuePackets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RescuePacketTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_packets_can_be_filtered_by_platform_and_brasilia_date(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 14:00:00 UTC'));
        $member = Member::create(['phone' => '21912345678', 'password' => 'member-password'])->refresh();
        $other = Member::create(['phone' => '21912345679', 'password' => 'member-password']);

        $packet = fn (int $id, string $platform, string $released, ?string $opened = null, ?Member $owner = null) =>
            RescuePacket::create([
                'member_id' => ($owner ?? $member)->id, 'platform_id' => $id, 'platform_binding_id' => $id,
                'platform_name' => $platform, 'point_quote_id' => $id, 'business_day' => '2026-12-01',
                'amount_cents' => 4000, 'calculation' => [], 'release_at' => $released, 'opened_at' => $opened,
            ]);

        $pending = $packet(1, 'AlphaBET', '2026-12-01 03:00:00');
        $record = $packet(2, 'AlphaBET', '2026-11-30 20:00:00', '2026-12-02 02:59:59');
        $packet(3, 'AlphaBET', '2026-12-01 02:59:59');
        $packet(4, 'AlphaBET', '2026-12-01 03:00:00', '2026-12-02 03:00:00');
        $packet(5, 'OtherBET', '2026-12-01 03:00:00');
        $packet(6, 'HiddenMemberBET', '2026-12-01 03:00:00', owner: $other);
        $packet(7, 'FutureBET', '2026-12-03 03:00:00');
        $literal = $packet(8, '100%BET', '2026-12-01 03:00:00');
        $filtered = '/api/v1/rescue-packets?platform_name=alphab&date_from=2026-12-01&date_to=2026-12-01';

        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0]);
        $packet(29, 'AlphaBET Plus', '2026-12-01 03:00:00');
        $packet(30, 'HistoryBET', '2026-11-10 03:00:00', '2026-11-10 10:00:00');
        $this->getJson('/api/v1/rescue-packets?platform_name_exact=AlphaBET&date_from=2026-12-01&date_to=2026-12-01')
            ->assertOk()->assertJsonPath('platform_names', ['100%BET', 'AlphaBET', 'AlphaBET Plus', 'HistoryBET', 'OtherBET'])
            ->assertJsonCount(1, 'pending')->assertJsonPath('pending.0.id', $pending->id)
            ->assertJsonCount(1, 'records.data')->assertJsonPath('records.data.0.id', $record->id);

        $this->getJson($filtered)->assertOk()
            ->assertJsonCount(2, 'pending')->assertJsonPath('pending.0.id', $pending->id)
            ->assertJsonCount(1, 'records.data')->assertJsonPath('records.data.0.id', $record->id)
            ->assertJsonPath('records.total', 1);

        for ($index = 9; $index < 29; $index++) {
            $packet($index, 'AlphaBET', '2026-11-30 20:00:00', '2026-12-01 10:00:00');
        }
        $this->getJson($filtered.'&page=2')->assertOk()->assertJsonPath('records.total', 21)
            ->assertJsonCount(1, 'records.data')->assertJsonPath('records.current_page', 2);

        $this->getJson('/api/v1/rescue-packets?platform_name=%25')->assertOk()
            ->assertJsonCount(1, 'pending')->assertJsonPath('pending.0.id', $literal->id);
        $this->getJson('/api/v1/rescue-packets?pending_only=1')->assertOk()
            ->assertJsonCount(5, 'pending')->assertJsonPath('records', null)->assertJsonMissingPath('platform_names');
        $this->getJson('/api/v1/rescue-packets?date_from=2026-12-02&date_to=2026-12-01')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_release_and_open_only_credits_the_member_once(): void
    {
        $member = Member::create(['phone' => '21912345678', 'password' => 'member-password']);
        $packet = RescuePacket::create([
            'member_id' => $member->id, 'platform_id' => 1, 'platform_binding_id' => 1,
            'platform_name' => 'A', 'point_quote_id' => 1, 'business_day' => '2026-11-29',
            'amount_cents' => 4000, 'calculation' => [], 'release_at' => now()->addMinute(),
        ]);
        $packets = app(RescuePackets::class);
        $this->actingAs($member, 'member')->withSession(['member_session_version' => 0])
            ->getJson('/api/v1/rescue-packets')->assertOk()
            ->assertJsonCount(0, 'pending');
        $this->travel(2)->minutes();
        $this->getJson('/api/v1/rescue-packets')->assertOk()->assertJsonCount(1, 'pending')
            ->assertJsonMissingPath('pending.0.amount_cents');
        $rain = "/api/v1/rescue-packets/{$packet->id}/rain";
        $this->postJson($rain)->assertOk()->assertJsonPath('play', true);
        $this->postJson($rain)->assertOk()->assertJsonPath('play', false);
        $other = Member::create(['phone' => '21912345679', 'password' => 'member-password']);
        $path = "/api/v1/rescue-packets/{$packet->id}/open";
        $this->app['auth']->forgetGuards();
        $this->actingAs($other, 'member')->withSession(['member_session_version' => 0])
            ->postJson($path)->assertNotFound();
        $packets->open($member, $packet->id);
        $packets->open($member, $packet->id);
        $this->assertSame(4000, $member->refresh()->available_balance_cents);
        $this->assertDatabaseCount('cash_balance_entries', 1);
    }
}
