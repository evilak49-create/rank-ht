<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\RescuePacket;
use App\Points\RescuePackets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RescuePacketTest extends TestCase
{
    use RefreshDatabase;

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
