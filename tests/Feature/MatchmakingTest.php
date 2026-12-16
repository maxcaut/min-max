<?php

namespace Tests\Feature;

use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchmakingTest extends TestCase
{
    use RefreshDatabase;

    public function test_three_strangers_are_matched_and_start_automatically(): void
    {
        $private = Room::create(['code' => 'PRIV01']);
        $code = $this->postJson('/api/rooms/matchmaking', ['name' => 'Uno'])->assertOk()->json('code');
        $firstSession = session()->all();
        $this->getJson('/api/rooms/'.$code)->assertJsonPath('is_public', true)->assertJsonPath('status', 'waiting');
        // Retrying does not allocate another seat.
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Uno'])->assertJsonPath('code', $code);
        $this->assertSame(1, Room::where('code', $code)->first()->players()->count());
        $this->flushSession();
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Due'])->assertJsonPath('code', $code);
        $this->getJson('/api/rooms/'.$code)->assertJsonCount(2, 'players')->assertJsonPath('status', 'waiting');
        $this->flushSession();
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Tre'])->assertJsonPath('code', $code);
        $this->getJson('/api/rooms/'.$code)->assertJsonPath('status', 'playing')->assertJsonCount(3, 'players')->assertJsonPath('players.0.hand', null)->assertJsonCount(3, 'players.2.hand');
        $this->withSession($firstSession)->getJson('/api/rooms/'.$code)->assertJsonPath('status', 'playing')->assertJsonCount(3, 'players.0.hand');
        $this->assertSame(0, $private->players()->count());
        $this->flushSession();
        $next = $this->postJson('/api/rooms/matchmaking', ['name' => 'Quattro'])->assertOk()->json('code');
        $this->assertNotSame($code, $next);
    }

    public function test_cancellation_and_stale_players_free_their_seats(): void
    {
        $code = $this->postJson('/api/rooms/matchmaking', ['name' => 'Uno'])->json('code');
        $this->flushSession();
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Due']);
        $this->travel(91)->seconds();
        $this->getJson('/api/rooms/'.$code)->assertOk()->assertJsonCount(1, 'players')->assertJsonPath('players.0.host', true);
        $this->assertDatabaseHas('participations', ['name' => 'Uno']);
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table('participations')->where('name', 'Uno')->value('left_at'));
        $this->postJson('/api/rooms/'.$code.'/leave')->assertOk();
        $this->assertDatabaseMissing('rooms', ['code' => $code]);
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Due'])->assertOk();
        $this->assertSame(1, Room::count());
    }

    public function test_new_arrivals_do_not_match_disconnected_players_or_bypass_queue(): void
    {
        $code = $this->postJson('/api/rooms/matchmaking', ['name' => 'Uno'])->json('code');
        $this->flushSession();
        $this->postJson('/api/rooms/'.$code.'/join', ['name' => 'Intruso'])->assertStatus(409);
        $this->postJson('/api/rooms/matchmaking', ['name' => ''])->assertUnprocessable();
        $this->travel(91)->seconds();
        $this->postJson('/api/rooms/matchmaking', ['name' => 'Nuovo'])->assertJsonPath('code', $code);
        $this->getJson('/api/rooms/'.$code)->assertJsonCount(1, 'players')->assertJsonPath('status', 'waiting')->assertJsonPath('players.0.host', true);
    }
}
