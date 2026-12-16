<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Services\BettingGame;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class BettingTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private array $players;

    private function table(array $stacks = [1000, 1000, 1000]): void
    {
        $this->room = Room::create(['code' => 'BET123']);
        $this->players = [];
        foreach ($stacks as $i => $chips) {
            $this->players[] = $this->room->players()->create(['name' => 'Amico '.$i, 'token' => 'token'.$i, 'is_host' => $i === 0, 'chips' => $chips]);
        }
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/action', ['action' => 'start'])->assertOk();
        $this->room->refresh();
    }

    private function asPlayer(int $i): void
    {
        $this->withSession(['player_BET123' => $this->players[$i]->token]);
    }

    private function bet(int $i, string $action, ?int $amount = null, int $status = 200): void
    {
        $this->asPlayer($i);
        $this->room->refresh();
        $this->postJson('/api/rooms/BET123/bet', ['action' => $action, 'amount' => $amount, 'expected_revision' => $this->room->revision])->assertStatus($status);
    }

    private function card(int $value): array
    {
        return ['value' => $value, 'suit' => 'coppe'];
    }

    private function knownCards(bool $bingo = false): void
    {
        $this->room->update(['board' => array_map($this->card(...), [2, 3, 4, 2])]);
        $values = [$bingo ? [2, 3, 4] : [5, 6, 7], [8, 9, 10], [11, 5, 6]];
        foreach ($this->players as $i => $player) {
            if ($player->fresh()->in_hand) {
                $player->update(['hand' => array_map($this->card(...), $values[$i % 3])]);
            }
        }
    }

    private function showdown(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->room->refresh();
            if ($this->room->status === 'finished') {
                return;
            }
            if ($this->room->betting['phase'] === 'declaration') {
                foreach ($this->players as $index => $player) {
                    if ($player->fresh()->in_hand && ! $player->fresh()->folded && ! isset($this->room->fresh()->betting['declarations'][$player->id])) {
                        $this->asPlayer($index);
                        $this->postJson('/api/rooms/BET123/declare', ['choice' => $index === 0 || $index === 2 ? 'min' : 'max'])->assertOk();
                    }
                }
            } elseif ($this->room->betting['phase'] === 'betting') {
                $actor = $this->room->players()->findOrFail($this->room->betting['actor']);
                $index = array_search($actor->id, array_map(fn ($p) => $p->id, $this->players), true);
                $this->bet($index, $actor->round_bet < $this->room->betting['current_bet'] ? 'call' : 'check');
            } else {
                $this->asPlayer(0);
                $this->postJson('/api/rooms/BET123/action', ['action' => 'reveal', 'expected_revealed' => $this->room->revealed])->assertOk();
            }
        }
        $this->fail('La mano non termina.');
    }

    public function test_declarations_are_required_and_cannot_be_changed_or_made_by_folded_players(): void
    {
        $this->table();
        $this->knownCards();
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'min'])->assertStatus(409);
        $this->bet(1, 'fold');
        while ($this->room->fresh()->betting['phase'] === 'betting') {
            $actor = $this->room->fresh()->betting['actor'];
            $this->bet($actor === $this->players[0]->id ? 0 : 2, 'check');
        }
        $this->assertSame(4, $this->room->fresh()->revealed);
        $this->assertSame('playing', $this->room->fresh()->status);
        $this->asPlayer(1);
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'min'])->assertStatus(409);
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'both'])->assertStatus(422);
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'min'])->assertOk();
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'max'])->assertStatus(409);
        $this->assertSame('playing', $this->room->fresh()->status);
        $this->asPlayer(2);
        $this->postJson('/api/rooms/BET123/declare', ['choice' => 'max'])->assertOk();
        $this->assertSame('betting', $this->room->fresh()->betting['phase']);
        $this->assertSame([], $this->room->fresh()->betting['pots']);
        $this->bet(2, 'raise', 20);
        $this->bet(0, 'call');
        $this->assertSame(70, array_sum(array_column($this->room->fresh()->betting['pots'], 'amount')));
        $this->assertSame(3000, (int) $this->room->players()->sum('chips'));
        $this->assertSame(4, $this->room->fresh()->revealed);
        $this->assertSame('finished', $this->room->fresh()->status);
    }

    public function test_two_players_choosing_the_same_category_have_one_winner_even_on_equal_totals(): void
    {
        foreach (['min', 'max'] as $choice) {
            foreach ([false, true] as $tied) {
                $this->table();
                $this->knownCards();
                if ($tied) {
                    $this->players[2]->update(['hand' => $this->players[0]->fresh()->hand]);
                }
                $this->bet(1, 'fold');
                while ($this->room->fresh()->betting['phase'] === 'betting') {
                    $actor = $this->room->fresh()->betting['actor'];
                    $this->bet($actor === $this->players[0]->id ? 0 : 2, 'check');
                }
                foreach ([0, 2] as $index) {
                    $this->asPlayer($index);
                    $this->postJson('/api/rooms/BET123/declare', ['choice' => $choice])->assertOk();
                }
                $this->showdown();
                $pot = $this->room->fresh()->betting['pots'][0];
                $this->assertCount(1, $pot['awards']);
                $this->assertSame(30, $pot['awards'][0]['amount']);
                $this->assertSame($choice, $pot['awards'][0]['kind']);
                $winner = $tied || $choice === 'max' ? 2 : 0;
                $this->assertSame($this->players[$winner]->id, $pot['awards'][0]['player_id']);
                $this->assertSame(3000, (int) $this->room->players()->sum('chips'));
                $this->room->delete();
            }
        }
    }

    public function test_turn_expires_after_thirty_seconds_and_is_visible_to_others(): void
    {
        $this->table([1000, 1000, 1000]);
        $this->asPlayer(0);
        $this->travel(29)->seconds();
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.actor', $this->players[1]->id);
        $this->travel(1)->seconds();
        $this->getJson('/api/rooms/BET123')
            ->assertJsonPath('betting.timeout_events.0.player_id', $this->players[1]->id)
            ->assertJsonCount(1, 'betting.timeout_events')
            ->assertJsonPath('players.1.folded', true)
            ->assertJsonPath('betting.player_actions.'.$this->players[1]->id.'.action', 'fold')
            ->assertJsonPath('betting.actor', $this->players[2]->id);
        $this->assertSame(now()->addSeconds(30)->timestamp, $this->room->fresh()->betting['turn_deadline']);
        // A later move must not hide the timeout from clients polling afterwards.
        $this->bet(2, 'check');
        $this->asPlayer(0);
        $this->getJson('/api/rooms/BET123')
            ->assertJsonPath('betting.actor', $this->players[0]->id)
            ->assertJsonPath('betting.timeout_events.0.player_id', $this->players[1]->id)
            ->assertJsonCount(1, 'betting.timeout_events');
        $this->getJson('/api/rooms/BET123')->assertJsonCount(1, 'betting.timeout_events');

    }

    public function test_late_move_is_rejected_and_timeout_is_saved(): void
    {
        $this->table();
        $this->travel(30)->seconds();
        $this->bet(1, 'check', status: 409);
        $this->assertTrue($this->players[1]->fresh()->folded);
        $this->bet(2, 'fold');
        $this->assertSame('finished', $this->room->fresh()->status);
        $this->asPlayer(0);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.timeout_events.0.player_id', $this->players[1]->id);
    }

    public function test_choices_remain_public_when_round_automatically_reveals(): void
    {
        $this->table();
        $this->bet(1, 'raise', 20);
        $this->bet(2, 'call');
        $this->bet(0, 'call');
        $this->asPlayer(1);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('revealed', 1)
            ->assertJsonPath('betting.player_actions.'.$this->players[0]->id.'.action', 'call')
            ->assertJsonPath('betting.player_actions.'.$this->players[1]->id.'.amount', 20);
    }

    public function test_ante_turns_validation_and_optimistic_locking(): void
    {
        $this->table();
        $this->assertSame(990, $this->players[0]->fresh()->chips);
        $this->assertSame(30, $this->room->players()->sum('committed'));
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/action', ['action' => 'reveal', 'expected_revealed' => 0])->assertStatus(409);
        $this->bet(0, 'check', status: 409);
        $this->bet(1, 'raise', 9, 422);
        $this->bet(1, 'raise', 1001, 422);
        $this->bet(1, 'raise', 20);
        $this->bet(2, 'call');
        $this->bet(0, 'check', status: 422);
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/bet', ['action' => 'call', 'expected_revision' => 0])->assertStatus(409);
        $this->bet(0, 'call');
        $this->assertSame(1, $this->room->fresh()->revealed);
        $this->assertSame(90, $this->room->players()->sum('committed'));
        $this->assertSame(2910, $this->room->players()->sum('chips'));
        $this->bet(0, 'call', status: 409);
    }

    public function test_five_rounds_split_pot_and_preserve_chips_between_hands(): void
    {
        $this->table();
        $this->knownCards();
        $this->showdown();
        $this->assertSame(3000, $this->room->players()->sum('chips'));
        $this->assertSame(1005, $this->players[0]->fresh()->chips);
        $this->assertSame(1005, $this->players[1]->fresh()->chips);
        $pots = $this->room->fresh()->betting['pots'];
        $this->assertSame(30, $pots[0]['amount']);
        $this->assertSame(['min', 'max'], array_column($pots[0]['awards'], 'kind'));
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/action', ['action' => 'reveal', 'expected_revealed' => 3])->assertStatus(409);
        $this->assertSame(3000, $this->room->players()->sum('chips'));
        $this->postJson('/api/rooms/BET123/action', ['action' => 'reset'])->assertOk();
        $this->assertSame(0, $this->room->players()->sum('committed'));
        $this->postJson('/api/rooms/BET123/action', ['action' => 'start'])->assertOk();
        $this->assertSame(2, $this->room->fresh()->hand_number);
        $this->assertSame($this->players[1]->id, $this->room->fresh()->betting['dealer']);
        $this->assertSame($this->players[2]->id, $this->room->fresh()->betting['actor']);
    }

    public function test_fold_awards_immediately_refunds_uncalled_and_keeps_cards_private(): void
    {
        $this->table();
        $this->bet(1, 'raise', 50);
        $this->bet(2, 'fold');
        $this->bet(0, 'fold');
        $this->assertSame('finished', $this->room->fresh()->status);
        $this->assertSame(990, $this->players[0]->fresh()->chips);
        $this->assertSame(1020, $this->players[1]->fresh()->chips);
        $this->asPlayer(0);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('players.1.hand', null)->assertJsonPath('board', [])->assertJsonPath('betting.uncontested', true)->assertJsonPath('betting.refunds.0.amount', 50);
    }

    public function test_three_way_all_in_has_side_pots_with_correct_eligibility(): void
    {
        $this->table([100, 200, 300]);
        $this->knownCards();
        $this->bet(1, 'all_in');
        $this->bet(2, 'call');
        $this->bet(0, 'all_in');
        $this->showdown();
        $pots = $this->room->fresh()->betting['pots'];
        $this->assertSame([300, 200], array_column($pots, 'amount'));
        $this->assertNotContains($this->players[0]->id, $pots[1]['eligible']);
        $this->assertSame([150, 250, 200], array_map(fn ($p) => $p->fresh()->chips, $this->players));
        $this->assertSame(600, $this->room->players()->sum('chips'));
    }

    public function test_bingo_wins_only_the_pots_to_which_it_contributed(): void
    {
        $this->table([100, 200, 300]);
        $this->knownCards(true);
        $this->bet(1, 'all_in');
        $this->bet(2, 'call');
        $this->bet(0, 'all_in');
        $this->showdown();
        $this->assertSame([300, 100, 200], array_map(fn ($p) => $p->fresh()->chips, $this->players));
        $this->assertSame('bingo', $this->room->fresh()->betting['pots'][0]['awards'][0]['kind']);
        $this->assertSame(['min', 'max'], array_column($this->room->fresh()->betting['pots'][1]['awards'], 'kind'));
    }

    public function test_short_all_in_does_not_reopen_a_completed_raise(): void
    {
        $this->table([1000, 1000, 35]);
        $this->bet(1, 'raise', 20);
        $this->bet(2, 'all_in');
        $this->bet(0, 'call');
        $this->asPlayer(1);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.can_raise', false)->assertJsonPath('betting.can_all_in', false)->assertJsonPath('betting.to_call', 5);
        $this->bet(1, 'raise', 45, 422);
        $this->bet(1, 'call');
        $this->assertSame(1, $this->room->fresh()->revealed);
        $this->assertSame(2035, $this->room->players()->sum('chips') + $this->room->players()->sum('committed'));
    }

    public function test_all_in_with_insufficient_call_creates_no_negative_balance(): void
    {
        $this->table([1000, 60, 1000]);
        $this->knownCards();
        $this->bet(1, 'all_in');
        $this->bet(2, 'call');
        $this->bet(0, 'call');
        $this->showdown();
        $this->assertSame(2060, $this->room->players()->sum('chips'));
        $this->assertSame(180, $this->room->fresh()->betting['pots'][0]['amount']);
    }

    public function test_zero_stack_spectators_and_short_ante_are_supported(): void
    {
        $this->table([1000, 5, 0, 5]);
        $this->knownCards();
        $this->assertSame('declaration', $this->room->fresh()->betting['phase']);
        $this->asPlayer(2);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('players.2.in_hand', false)->assertJsonPath('players.2.hand', [])->assertJsonPath('players.2.total', null);
        $this->showdown();
        $this->assertSame(1010, $this->room->players()->sum('chips'));
        $this->assertSame(15, $this->room->fresh()->betting['pots'][0]['amount']);
        $this->assertSame(5, $this->room->fresh()->betting['refunds'][0]['amount']);
    }

    public function test_ties_and_odd_chips_are_distributed_without_loss(): void
    {
        $this->table([11, 11, 11]);
        $this->knownCards();
        foreach ($this->players as $p) {
            $p->update(['hand' => array_map($this->card(...), [5, 6, 7])]);
        }
        $this->bet(1, 'all_in');
        $this->bet(2, 'all_in');
        $this->bet(0, 'call');
        $this->showdown();
        $this->assertSame(33, $this->room->players()->sum('chips'));
        $this->assertSame([8, 16, 9], array_map(fn ($p) => $p->fresh()->chips, $this->players));
    }

    public function test_folded_player_cannot_win_bingo_or_see_other_folded_hands(): void
    {
        $this->table([1000, 1000, 1000]);
        $this->knownCards(true);
        $this->bet(1, 'check');
        $this->bet(2, 'raise', 10);
        $this->bet(0, 'fold');
        $this->bet(1, 'call');
        $this->showdown();
        $this->asPlayer(1);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('winners.bingo', [])->assertJsonPath('players.0.hand', null)->assertJsonPath('players.0.bingo', false);
        foreach ($this->room->fresh()->betting['pots'] as $pot) {
            foreach ($pot['awards'] as $award) {
                $this->assertNotSame($this->players[0]->id, $award['player_id']);
            }
        }
        $this->assertSame(3000, $this->room->players()->sum('chips'));
    }

    public function test_a_short_opening_all_in_can_be_completed_after_a_check(): void
    {
        $this->table([1000, 1000, 15]);
        $this->bet(1, 'check');
        $this->bet(2, 'all_in');
        $this->asPlayer(0);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.min_raise_to', 10);
        $this->bet(0, 'call');
        $this->asPlayer(1);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.can_raise', true);
        $this->bet(1, 'raise', 10);
        $this->asPlayer(0);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.can_raise', true)->assertJsonPath('betting.min_raise_to', 20);
        $this->bet(0, 'call');
        $this->showdown();
        $this->assertSame(2015, $this->room->players()->sum('chips'));
    }

    public function test_cumulative_short_all_ins_reopen_the_raise(): void
    {
        $this->table([50, 1000, 40, 1000]);
        $this->bet(1, 'raise', 20);
        $this->bet(2, 'all_in');
        $this->bet(3, 'call');
        $this->bet(0, 'all_in');
        $this->asPlayer(1);
        $this->getJson('/api/rooms/BET123')->assertJsonPath('betting.to_call', 20)->assertJsonPath('betting.can_raise', true)->assertJsonPath('betting.min_raise_to', 60);
        $this->bet(1, 'raise', 60);
        $this->bet(3, 'call');
        $this->showdown();
        $this->assertSame(2090, $this->room->players()->sum('chips'));
    }

    public function test_empty_raise_invalid_amount_and_nonmember_cannot_mutate_chips(): void
    {
        $this->table();
        $this->bet(1, 'raise', null, 422);
        $this->asPlayer(1);
        $this->postJson('/api/rooms/BET123/bet', ['action' => 'raise', 'amount' => 10.5, 'expected_revision' => $this->room->revision])->assertUnprocessable();
        $this->postJson('/api/rooms/BET123/bet', ['action' => 'raise', 'amount' => -10, 'expected_revision' => $this->room->revision])->assertUnprocessable();
        $this->flushSession();
        $this->postJson('/api/rooms/BET123/bet', ['action' => 'all_in', 'expected_revision' => $this->room->revision])->assertNotFound();
        $this->assertSame(2970, $this->room->players()->sum('chips'));
        $this->assertSame(30, $this->room->players()->sum('committed'));
    }

    public function test_a_second_hand_keeps_the_previous_winnings(): void
    {
        $this->table();
        $this->knownCards(true);
        $this->showdown();
        $this->assertSame([1020, 990, 990], array_map(fn ($p) => $p->fresh()->chips, $this->players));
        $this->asPlayer(0);
        $this->postJson('/api/rooms/BET123/action', ['action' => 'reset'])->assertOk();
        $this->postJson('/api/rooms/BET123/action', ['action' => 'start'])->assertOk();
        $this->assertSame([1010, 980, 980], array_map(fn ($p) => $p->fresh()->chips, $this->players));
    }

    public function test_eight_player_simulations_conserve_every_chip(): void
    {
        $game = new BettingGame;
        $random = new Randomizer(new Mt19937(42));
        for ($simulation = 0; $simulation < 24; $simulation++) {
            $room = Room::create(['code' => sprintf('SIM%03d', $simulation)]);
            foreach (range(0, 7) as $seat) {
                $room->players()->create(['name' => 'Amico '.$seat, 'token' => 'sim'.$simulation.'-'.$seat, 'chips' => $random->getInt(1, 1000)]);
            }
            $total = (int) $room->players()->sum('chips');
            $room->refresh();
            $game->start($room);
            $room->save();
            for ($step = 0; $step < 200 && $room->status !== 'finished'; $step++) {
                if ($room->betting['phase'] === 'declaration') {
                    foreach ($room->players()->where('in_hand', true)->where('folded', false)->get() as $player) {
                        $game->declare($room, $player, $random->getInt(0, 1) ? 'min' : 'max');
                    }
                } elseif ($room->betting['phase'] === 'reveal') {
                    $game->reveal($room, $room->revealed);
                } else {
                    $players = $room->players()->get();
                    $actor = $players->firstWhere('id', $room->betting['actor']);
                    $options = $game->publicBetting($room, $actor, $players);
                    $action = $options['to_call'] > 0 ? 'call' : 'check';
                    $amount = null;
                    $choice = $random->getInt(0, 4);
                    if ($choice === 0) {
                        $action = 'fold';
                    }
                    if ($choice === 1 && $options['can_all_in']) {
                        $action = 'all_in';
                    }
                    if ($choice === 2 && $options['can_raise'] && $options['max_raise_to'] >= $options['min_raise_to']) {
                        $action = 'raise';
                        $amount = $random->getInt($options['min_raise_to'], $options['max_raise_to']);
                    }
                    $game->bet($room, $actor, $action, $amount);
                }
                $room->save();
                $players = $room->players()->get();
                $this->assertTrue($players->every(fn ($p) => $p->chips >= 0 && $p->committed >= 0));
                $this->assertSame($total,(int) ($players->sum('chips') + ($room->status === 'finished' ? 0 : $players->sum('committed'))));
            }
            $this->assertSame('finished',$room->status);
            $this->assertSame($total,(int) $room->players()->sum('chips'));
        }
    }
}
