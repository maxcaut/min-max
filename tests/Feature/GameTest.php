<?php

namespace Tests\Feature;

use App\Models\Player;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GameTest extends TestCase
{
    use RefreshDatabase;

    private function setupRoom(int $count = 2): array
    {
        $room = Room::create(['code' => 'ABC123']);
        $players = [];
        for ($i = 0; $i < $count; $i++) {
            $players[] = $room->players()->create(['name' => 'Giocatore '.$i, 'token' => str_repeat((string) $i, 64), 'is_host' => $i === 0]);
        }

        return [$room, $players];
    }

    private function login(Room $room, Player $player): static
    {
        return $this->withSession(['player_'.$room->code => $player->token]);
    }

    private function closeBettingRound(Room $room): void
    {
        $revealed = $room->fresh()->revealed;
        for ($i = 0; $i < 20; $i++) {
            $room->refresh();
            if ($room->revealed !== $revealed || $room->status === 'finished' || ($room->betting['phase'] ?? '') !== 'betting') {
                return;
            }
            $actor = $room->players()->findOrFail($room->betting['actor']);
            $this->login($room, $actor);
            $this->postJson('/api/rooms/ABC123/bet', ['action' => 'check', 'expected_revision' => $room->revision])->assertOk();
        }
        $this->fail('Il giro di puntate non si chiude.');
    }

    public function test_landing_and_room_creation(): void
    {
        $this->get('/')->assertOk()->assertSee('Raduna la compagnia.');
        $response = $this->postJson('/api/rooms', ['name' => 'Marco'])->assertCreated();
        $code = $response->json('code');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $code);
        $this->getJson('/api/rooms/'.$code)->assertOk()->assertJsonPath('players.0.name', 'Marco');
    }

    public function test_room_has_eight_seats_and_no_ninth(): void
    {
        [$room] = $this->setupRoom(7);
        $this->postJson('/api/rooms/ABC123/join', ['name' => 'Ottavo'])->assertOk();
        $this->flushSession();
        $this->postJson('/api/rooms/ABC123/join', ['name' => 'Nono'])->assertStatus(409);
        $this->assertSame(8, $room->players()->count());
    }

    public function test_start_deals_unique_cards_and_hides_other_hands(): void
    {
        [$room,$p] = $this->setupRoom(8);
        $this->login($room, $p[0]);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertOk();
        $state = $this->getJson('/api/rooms/ABC123')->assertOk()->assertJsonPath('board', [])->assertJsonPath('players.1.hand', null)->assertJsonPath('players.1.total', null);
        $this->assertCount(3, $state->json('players.0.hand'));
        $cards = $room->fresh()->board;
        foreach ($room->players as $player) {
            $cards = array_merge($cards, $player->hand);
        }
        $this->assertCount(28, $cards);
        $this->assertCount(28, array_unique(array_map(fn ($c) => $c['suit'].$c['value'], $cards)));
    }

    public function test_host_only_and_three_funded_players_required(): void
    {
        [$room,$p] = $this->setupRoom(1);
        $this->login($room, $p[0]);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertStatus(422);
        $guest = $room->players()->create(['name' => 'Guest', 'token' => 'guest']);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertStatus(422);
        $third = $room->players()->create(['name' => 'Third', 'token' => 'third', 'chips' => 0]);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertStatus(422);
        $this->assertSame('waiting', $room->fresh()->status);
        $this->assertSame(0, $room->players()->sum('committed'));
        $third->update(['chips' => 1000]);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertOk();
        $this->login($room, $guest);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertForbidden();
    }

    public function test_nonmembers_cannot_read_the_room(): void
    {
        $this->setupRoom();
        $this->getJson('/api/rooms/ABC123')->assertNotFound();
    }

    public function test_reveal_discards_every_matching_card_and_detects_bingo(): void
    {
        [$room,$p] = $this->setupRoom(3);
        $card = fn ($v, $s = 'denari') => ['value' => $v, 'suit' => $s];
        $this->login($room, $p[0]);
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'start'])->assertOk();
        $room->refresh()->update(['board' => [$card(2), $card(2, 'coppe'), $card(11), $card(2, 'bastoni')]]);
        $state = $room->betting;
        $state['deck'] = [$card(2, 'spade'), $card(5), $card(11, 'coppe'), $card(6)];
        $room->update(['betting' => $state]);
        $p[0]->update(['hand' => [$card(2, 'spade'), $card(5, 'bastoni'), $card(11, 'spade')]]);
        $p[1]->update(['hand' => [$card(3), $card(4), $card(10)]]);
        $this->login($room, $p[0]);
        $this->closeBettingRound($room);
        $this->getJson('/api/rooms/ABC123')->assertJsonPath('players.0.count', 2)->assertJsonPath('players.0.total', 16)->assertJsonCount(1, 'board');
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'reveal', 'expected_revealed' => 0])->assertStatus(409);
        $this->closeBettingRound($room);
        $this->assertSame([2, 5], array_column(array_slice($room->fresh()->board, 0, 2), 'value'));
        $this->assertCount(2, $room->fresh()->betting['discards']);
        $this->login($room, $p[0]);
        $this->closeBettingRound($room);
        $this->login($room, $p[0]);
        $this->closeBettingRound($room);
        $this->getJson('/api/rooms/ABC123')->assertJsonPath('betting.phase', 'declaration')->assertJsonPath('players.1.hand', null);
        $this->assertSame([2, 5, 11, 6], array_column($room->fresh()->board, 'value'));
        $this->assertCount(4, $room->fresh()->betting['discards']);
        $this->assertSame([], $room->fresh()->betting['deck']);
        foreach ($p as $index => $player) {
            $this->login($room, $player);
            $this->postJson('/api/rooms/ABC123/declare', ['choice' => $index === 0 ? 'min' : 'max'])->assertOk();
        }
        $this->closeBettingRound($room);
        $this->login($room, $p[0]);
        $this->getJson('/api/rooms/ABC123')->assertJsonPath('status', 'finished')->assertJsonPath('players.0.total', 0)->assertJsonPath('players.1.total', 17)->assertJsonPath('winners.bingo.0', $p[0]->id)->assertJsonCount(3, 'players.1.hand');
        $this->postJson('/api/rooms/ABC123/action', ['action' => 'reset'])->assertOk();
        $this->getJson('/api/rooms/ABC123')->assertJsonPath('status', 'waiting')->assertJsonPath('board', [])->assertJsonPath('players.0.hand', []);
    }

    public function test_bingo_requires_matching_multiplicities_and_ties_are_shared(): void
    {
        [$room,$p] = $this->setupRoom();
        $card = fn ($v) => ['value' => $v, 'suit' => 'coppe'];
        $room->update(['status' => 'finished', 'revealed' => 4, 'board' => [$card(2), $card(2), $card(3), $card(4)], 'betting' => ['declarations' => [$p[0]->id => 'min', $p[1]->id => 'max']]]);
        foreach ($p as $player) {
            $player->update(['in_hand' => true, 'hand' => [$card(2), $card(3), $card(3)]]);
        }
        $this->login($room, $p[0]);
        $this->getJson('/api/rooms/ABC123')->assertJsonPath('winners.bingo', [])->assertJsonCount(1, 'winners.min')->assertJsonCount(1, 'winners.max');
    }

    public function test_joining_started_game_is_rejected(): void
    {
        [$room] = $this->setupRoom();
        $room->update(['status' => 'playing']);
        $this->postJson('/api/rooms/ABC123/join', ['name' => 'Ritardatario'])->assertStatus(409);
    }

    public function test_host_can_leave_and_transfers_control(): void
    {
        [$room,$p] = $this->setupRoom();
        $this->login($room, $p[0]);
        $this->postJson('/api/rooms/ABC123/leave')->assertOk();
        $this->assertTrue($p[1]->fresh()->is_host);
    }

    public function test_invalid_name_rejected(): void
    {
        $this->postJson('/api/rooms', ['name' => ''])->assertUnprocessable();
    }
}
