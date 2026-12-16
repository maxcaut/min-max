<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Services\BettingGame;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_requires_password_and_supports_logout_and_revocation(): void
    {
        config(['admin.password' => 'a-strong-test-password']);
        $this->get('/admin')->assertOk()->assertSee('Accedi')->assertDontSee('Ingressi');
        $this->post('/admin/login', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/admin/login', ['password' => 'a-strong-test-password'])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('Ingressi');
        config(['admin.password' => 'another-strong-password']);
        $this->get('/admin')->assertDontSee('Ingressi');
        $this->post('/admin/login', ['password' => 'another-strong-password'])->assertRedirect('/admin');
        $this->post('/admin/logout')->assertRedirect('/admin');
        $this->get('/admin')->assertDontSee('Ingressi');
    }

    public function test_unconfigured_admin_is_disabled(): void
    {
        config(['admin.password' => null]);
        $this->get('/admin')->assertStatus(503);
        $this->post('/admin/login', ['password' => ''])->assertStatus(503);
    }

    public function test_presence_updates_and_explicit_leave_preserves_history(): void
    {
        $code = $this->postJson('/api/rooms', ['name' => 'Visitante'])->json('code');
        $this->travel(2)->minutes();
        $this->getJson('/api/rooms/'.$code)->assertOk();
        $this->assertEquals(now()->format('Y-m-d H:i:s'), DB::table('participations')->first()->last_seen_at);
        $this->postJson('/api/rooms/'.$code.'/leave')->assertOk();
        $this->assertDatabaseCount('players', 0);
        $this->assertDatabaseCount('rooms', 0);
        $this->assertDatabaseCount('participations', 1);
        $this->assertNotNull(DB::table('participations')->first()->left_at);
    }

    public function test_history_survives_leave_and_counts_only_funded_players(): void
    {
        $room = Room::create(['code' => 'ABC123']);
        for ($i = 0; $i < 4; $i++) {
            $room->players()->create(['name' => 'Player '.$i, 'token' => 'token'.$i, 'chips' => $i === 3 ? 0 : 1000]);
        }
        DB::transaction(fn () => app(BettingGame::class)->start($room->fresh()));
        $this->assertDatabaseCount('hand_history', 1);
        $this->assertEquals(3, DB::table('participations')->sum('hands_played'));
        $room->players()->first()->delete();
        $this->assertDatabaseCount('participations', 4);
        $this->assertNotNull(DB::table('participations')->first()->left_at);
        $room->delete();
        $this->assertDatabaseCount('room_history', 1);
        $this->assertDatabaseCount('participations', 4);
        config(['admin.password' => 'a-strong-test-password']);
        $this->post('/admin/login', ['password' => 'a-strong-test-password']);
        $this->get('/admin?name=Player%200')->assertOk()->assertSee('ABC123')->assertSee('Player 0')->assertDontSee('Player 1');
    }
}
