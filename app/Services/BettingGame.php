<?php

namespace App\Services;

use App\Models\Player;
use App\Models\Room;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** All mutations run inside a transaction with the room row locked. */
class BettingGame
{
    public const ANTE = 10;

    public const MIN_BET = 10;

    public function start(Room $room): void
    {
        abort_unless($room->status === 'waiting', 409, 'La partita è già iniziata.');
        $players = $room->players()->orderBy('id')->get();
        $seated = $players->where('chips', '>', 0)->values();
        abort_if($seated->count() < 3, 422, 'Servono almeno 3 giocatori con fiches.');
        $deck = [];
        foreach (['denari', 'coppe', 'spade', 'bastoni'] as $suit) {
            foreach (range(2, 11) as $value) {
                $deck[] = ['value' => $value, 'suit' => $suit];
            }
        }
        shuffle($deck);
        $previousDealer = $room->betting['dealer'] ?? null;
        $dealer = $previousDealer ? $this->orderedAfter($seated, $previousDealer)->first()->id : $seated->first()->id;
        $room->board = array_splice($deck, 0, 4);
        $room->status = 'playing';
        $room->revealed = 0;
        $room->hand_number++;
        $room->betting = ['dealer' => $dealer, 'phase' => 'betting', 'current_bet' => 0, 'min_raise' => self::MIN_BET, 'pending' => [], 'acted_at' => [], 'actor' => null, 'pots' => [], 'refunds' => []];
        foreach ($players as $player) {
            $inHand = $player->chips > 0;
            $ante = $inHand ? min(self::ANTE, $player->chips) : 0;
            $player->fill(['chips' => $player->chips - $ante, 'committed' => $ante, 'round_bet' => 0, 'folded' => false, 'in_hand' => $inHand, 'hand' => $inHand ? array_splice($deck, 0, 3) : null])->save();
        }
        $state = $room->betting;
        $state['deck'] = $deck;
        $room->betting = $state;
        DB::table('hand_history')->insert([
            'room_id' => $room->id, 'number' => $room->hand_number, 'started_at' => now(),
        ]);
        DB::table('participations')->whereIn('player_id', $seated->pluck('id'))->increment('hands_played');
        $this->openRound($room, $players);
    }

    private function orderedAfter(Collection $players, int $id): Collection
    {
        $players = $players->sortBy('id')->values();
        $index = $players->search(fn ($p) => $p->id === $id);
        if ($index === false) {
            return $players->where('id', '>', $id)->concat($players->where('id', '<=', $id))->values();
        }

        return $players->slice($index + 1)->concat($players->slice(0, $index + 1))->values();
    }

    private function contenders(Collection $players): Collection
    {
        return $players->filter(fn ($p) => $p->in_hand && ! $p->folded)->values();
    }

    private function openRound(Room $room, Collection $players): void
    {
        $state = $room->betting;
        $state['phase'] = 'betting';
        $state['current_bet'] = 0;
        $state['min_raise'] = self::MIN_BET;
        $state['acted_at'] = [];
        foreach ($players as $p) {
            $p->round_bet = 0;
            $p->save();
        }
        $canAct = $this->contenders($players)->where('chips', '>', 0);
        $state['pending'] = $canAct->count() > 1 ? $this->orderedAfter($canAct, $state['dealer'])->pluck('id')->all() : [];
        $state['actor'] = $state['pending'][0] ?? null;
        if ($state['actor'] === null) {
            $state['phase'] = 'reveal';
        }
        $state['turn_deadline'] = $state['actor'] === null ? null : now()->addSeconds(30)->timestamp;
        $room->betting = $state;
        $this->autoReveal($room);
    }

    private function autoReveal(Room $room): void
    {
        if ($room->status === 'playing' && ($room->betting['phase'] ?? '') === 'reveal') {
            if ($room->revealed === 4) {
                $this->settle($room, $room->players()->orderBy('id')->get());
            } else {
                $this->reveal($room, $room->revealed);
            }
        }
    }

    public function expireTurn(Room $room): bool
    {
        $state = $room->betting ?? [];
        if ($room->status !== 'playing' || ($state['phase'] ?? '') !== 'betting' || ! isset($state['turn_deadline']) || now()->timestamp < $state['turn_deadline']) {
            return false;
        }
        $this->bet($room, $room->players()->findOrFail($state['actor']), 'fold', null);
        $updated = $room->betting;
        $updated['timeout_events'][] = ['id' => $room->hand_number.':'.($room->revision + 1), 'player_id' => $state['actor']];
        $room->betting = $updated;
        $room->revision++;
        $room->save();

        return true;
    }

    private function minimumRaiseTo(array $state): int
    {
        return $state['current_bet'] < self::MIN_BET ? self::MIN_BET : $state['current_bet'] + $state['min_raise'];
    }

    public function canRaise(Room $room, Player $player, Collection $players): bool
    {
        $state = $room->betting;
        $actedAt = $state['acted_at'][$player->id] ?? null;
        $hasOpponent = $this->contenders($players)->contains(fn ($p) => $p->id !== $player->id && $p->chips > 0);

        return $hasOpponent && ($actedAt === null || $actedAt === 0 || $state['min_raise'] <= $state['current_bet'] - $actedAt);
    }

    public function bet(Room $room, Player $player, string $action, ?int $target): void
    {
        $state = $room->betting;
        abort_unless($room->status === 'playing' && ($state['phase'] ?? '') === 'betting', 409, 'Questo giro di puntate è chiuso.');
        abort_unless($state['actor'] === $player->id, 409, 'Aspetta il tuo turno.');
        abort_unless($player->in_hand && ! $player->folded && $player->chips > 0, 409, 'Non puoi più puntare in questa mano.');
        $players = $room->players()->orderBy('id')->get();
        $player = $players->firstWhere('id', $player->id);
        $due = max(0, $state['current_bet'] - $player->round_bet);
        $maxTotal = $player->round_bet + $player->chips;
        $raised = false;
        $paid = 0;
        if ($action === 'fold') {
            $player->folded = true;
        } elseif ($action === 'check') {
            abort_if($due > 0, 422, 'Per restare devi chiamare la puntata.');
        } elseif ($action === 'call') {
            abort_if($due === 0, 422, 'Non ci sono puntate da chiamare: puoi fare check.');
            $paid = min($due, $player->chips);
        } else {
            $target = $action === 'all_in' ? $maxTotal : $target;
            abort_if($target === null || $target <= $player->round_bet || $target > $maxTotal, 422, 'Importo non valido o fiches insufficienti.');
            if ($target > $state['current_bet']) {
                abort_unless($this->canRaise($room, $player, $players), 422, 'Il rilancio non è consentito: puoi chiamare o passare.');
                $minimum = $this->minimumRaiseTo($state);
                abort_if($target < $minimum && $target !== $maxTotal, 422, 'Il rilancio minimo porta la puntata a '.$minimum.' fiches.');
                if ($target >= $minimum) {
                    $state['min_raise'] = $state['current_bet'] < self::MIN_BET ? $target : $target - $state['current_bet'];
                    $state['acted_at'] = [];
                }
                $state['current_bet'] = $target;
                $raised = true;
            } else {
                abort_unless($action === 'all_in' && $target === $maxTotal, 422, 'Per puntare devi superare la puntata attuale.');
            }
            $paid = $target - $player->round_bet;
        }
        $player->chips -= $paid;
        $player->round_bet += $paid;
        $player->committed += $paid;
        $player->save();
        $state['acted_at'][$player->id] = $state['current_bet'];
        $state['last_action'] = ['player_id' => $player->id, 'action' => $action, 'amount' => $paid];
        $state['player_actions'][$player->id] = $state['last_action'];
        $contenders = $this->contenders($players);
        if ($contenders->count() === 1) {
            $room->betting = $state;
            $this->settle($room, $players, true);

            return;
        }
        $pending = array_values(array_filter($state['pending'], fn ($id) => $id !== $player->id));
        $canAct = $contenders->where('chips', '>', 0);
        if ($raised) {
            $pending = array_values(array_unique(array_merge($pending, $canAct->filter(fn ($p) => $p->round_bet < $state['current_bet'])->pluck('id')->all())));
        }
        $pending = $this->orderedAfter($canAct, $player->id)->filter(fn ($p) => in_array($p->id, $pending, true))->pluck('id')->values()->all();
        // A sole player with chips cannot bet into opponents who are all-in.
        if ($canAct->count() === 1 && $canAct->first()->round_bet >= $state['current_bet']) {
            $pending = [];
        }
        $state['pending'] = $pending;
        $state['actor'] = $pending[0] ?? null;
        $state['phase'] = $state['actor'] === null ? 'reveal' : 'betting';
        $state['turn_deadline'] = $state['actor'] === null ? null : now()->addSeconds(30)->timestamp;
        $room->betting = $state;
        if ($state['phase'] === 'reveal') {
            $this->refundUncalled($room, $players);
            $this->autoReveal($room);
        }
    }

    public function reveal(Room $room, int $expected): void
    {
        abort_unless($room->status === 'playing', 409, 'Non ci sono carte da scoprire.');
        abort_unless(($room->betting['phase'] ?? '') === 'reveal', 409, 'Prima bisogna completare il giro di puntate.');
        abort_unless($expected === $room->revealed, 409, 'Il tavolo è cambiato. Riprova.');
        $players = $room->players()->orderBy('id')->get();
        $board = $room->board;
        $values = array_column(array_slice($board, 0, $room->revealed), 'value');
        $state = $room->betting;
        // Recover the remaining cards for hands started before the deck was persisted.
        if (! isset($state['deck'])) {
            $used = $board;
            foreach ($players as $player) {
                $used = array_merge($used, $player->hand ?? []);
            }
            $state['deck'] = [];
            foreach (['denari', 'coppe', 'spade', 'bastoni'] as $suit) {
                foreach (range(2, 11) as $value) {
                    $card = ['value' => $value, 'suit' => $suit];
                    if (! in_array($card, $used)) {
                        $state['deck'][] = $card;
                    }
                }
            }
            shuffle($state['deck']);
        }
        while (in_array($board[$room->revealed]['value'], $values, true)) {
            $state['discards'][] = $board[$room->revealed];
            $replacement = array_shift($state['deck']);
            abort_if($replacement === null, 409, 'Non ci sono più carte disponibili nel mazzo.');
            $board[$room->revealed] = $replacement;
        }
        $room->board = $board;
        $room->betting = $state;
        $room->revealed++;
        if ($room->revealed === 4) {
            $state = $room->betting;
            $state['phase'] = 'declaration';
            $state['actor'] = null;
            $state['pending'] = [];
            $state['turn_deadline'] = null;
            $state['declarations'] = [];
            $room->betting = $state;
        } else {
            $this->openRound($room, $players);
        }
    }

    private function refundUncalled(Room $room, Collection $players): void
    {
        $contributors = $players->where('committed', '>', 0)->sortByDesc('committed')->values();
        if ($contributors->isEmpty()) {
            return;
        }
        $top = $contributors->first();
        $refund = $top->committed - ($contributors->get(1)?->committed ?? 0);
        if ($refund > 0 && ! $top->folded) {
            $top->chips += $refund;
            $top->committed -= $refund;
            $top->round_bet = max(0, $top->round_bet - $refund);
            $top->save();
            $state = $room->betting;
            $state['refunds'][] = ['player_id' => $top->id, 'amount' => $refund];
            $room->betting = $state;
        }
    }

    public function declare(Room $room, Player $player, string $choice): void
    {
        abort_unless($room->status === 'playing' && ($room->betting['phase'] ?? '') === 'declaration', 409, 'Non è il momento di dichiarare.');
        abort_unless($player->in_hand && ! $player->folded, 409, 'Non sei più in gioco.');
        abort_unless(in_array($choice, ['min', 'max'], true), 422, 'Scegli minima o massima.');
        $state = $room->betting;
        abort_if(isset($state['declarations'][$player->id]), 409, 'Hai già dichiarato.');
        $state['declarations'][$player->id] = $choice;
        $room->betting = $state;
        $players = $room->players()->orderBy('id')->get();
        if ($this->contenders($players)->every(fn ($p) => isset($state['declarations'][$p->id]))) {
            $this->openRound($room, $players);
        }
    }

    public function winners(Room $room, Collection $players): array
    {
        $scores = $players->mapWithKeys(fn ($p) => [$p->id => $this->score($room, $p)]);
        $choices = $room->betting['declarations'] ?? [];
        $sameChoiceDuel = $players->count() === 2 && count(array_unique(array_map(fn ($p) => $choices[$p->id] ?? null, $players->all()))) === 1;
        $bingo = $sameChoiceDuel ? [] : $players->filter(fn ($p) => $this->isBingo($room, $p))->pluck('id')->values()->all();
        $result = ['bingo' => $bingo, 'min' => [], 'max' => []];
        if ($bingo) {
            return $result;
        }
        foreach (['min', 'max'] as $kind) {
            $candidates = $players->filter(fn ($p) => ($choices[$p->id] ?? null) === $kind);
            $target = $kind === 'min' ? $candidates->min(fn ($p) => $scores[$p->id]) : $candidates->max(fn ($p) => $scores[$p->id]);
            $tied = $candidates->filter(fn ($p) => $scores[$p->id] === $target);
            // In a same-choice duel, seat order after the dealer breaks equal totals.
            $result[$kind] = ($sameChoiceDuel ? $this->orderedAfter($tied, $room->betting['dealer'])->take(1) : $tied)->pluck('id')->values()->all();
        }

        return $result;
    }

    public function score(Room $room, Player $player): int
    {
        $values = array_column(array_slice($room->board ?? [], 0, $room->revealed), 'value');

        return array_sum(array_map(fn ($c) => in_array($c['value'], $values, true) ? 0 : $c['value'], $player->hand ?? []));
    }

    public function isBingo(Room $room, Player $player): bool
    {
        if ($room->revealed !== 4) {
            return false;
        }
        $hand = array_column($player->hand ?? [], 'value');
        $board = array_column($room->board ?? [], 'value');
        foreach ($hand as $value) {
            $index = array_search($value, $board, true);
            if ($index === false) {
                return false;
            }
            unset($board[$index]);
        }

        return count($hand) === 3;
    }

    private function award(int $amount, array $ids, string $kind, Room $room, Collection $players): array
    {
        $ordered = $this->orderedAfter($players->whereIn('id', $ids), $room->betting['dealer'])->pluck('id')->all();
        $awards = [];
        foreach ($ordered as $i => $id) {
            $share = intdiv($amount, count($ordered)) + ($i < $amount % count($ordered) ? 1 : 0);
            if ($share > 0) {
                $player = $players->firstWhere('id', $id);
                $player->chips += $share;
                $player->save();
                $awards[] = ['player_id' => $id, 'amount' => $share, 'kind' => $kind];
            }
        }

        return $awards;
    }

    private function settle(Room $room, Collection $players, bool $uncontested = false): void
    {
        abort_if($room->status === 'finished', 409, 'Il piatto è già stato assegnato.');
        $this->refundUncalled($room, $players);
        $state = $room->betting;
        $pots = [];
        $levels = $players->where('committed', '>', 0)->pluck('committed')->unique()->sort()->values();
        $previous = 0;
        foreach ($levels as $level) {
            $contributors = $players->where('committed', '>=', $level);
            $amount = ($level - $previous) * $contributors->count();
            $previous = $level;
            $eligible = $this->contenders($contributors);
            // Every contested layer must have at least one live contributor.
            if ($eligible->isEmpty()) {
                throw new \LogicException('Piatto privo di giocatori aventi diritto.');
            }
            if ($eligible->count() === 1) {
                $awards = $this->award($amount, $eligible->pluck('id')->all(), $uncontested ? 'uncontested' : 'sole_eligible', $room, $players);
                $winners = null;
            } else {
                $winners = $this->winners($room, $eligible);
                $awards = $winners['bingo'] ? $this->award($amount, $winners['bingo'], 'bingo', $room, $players) : array_merge(
                    $this->award($winners['max'] ? intdiv($amount + 1, 2) : $amount, $winners['min'], 'min', $room, $players),
                    $this->award($winners['min'] ? intdiv($amount, 2) : $amount, $winners['max'], 'max', $room, $players)
                );
            }
            $pots[] = ['amount' => $amount, 'eligible' => $eligible->pluck('id')->all(), 'winners' => $winners, 'awards' => $awards];
        }
        $state['turn_deadline'] = null;
        $state['phase'] = 'settled';
        $state['actor'] = null;
        $state['pending'] = [];
        $state['pots'] = $pots;
        $state['uncontested'] = $uncontested;
        $room->betting = $state;
        $room->status = 'finished';
    }

    public function reset(Room $room): void
    {
        abort_unless($room->status === 'finished', 409, 'Completa prima la partita.');
        $room->status = 'waiting';
        $room->revealed = 0;
        $room->board = null;
        $room->betting = ['phase' => 'waiting', 'dealer' => $room->betting['dealer'] ?? null];
        $room->players()->update(['hand' => null, 'committed' => 0, 'round_bet' => 0, 'folded' => false, 'in_hand' => false]);
    }

    public function publicBetting(Room $room, Player $me, Collection $players): array
    {
        $state = $room->betting ?? [];
        $phase = $state['phase'] ?? 'waiting';
        $currentBet = $state['current_bet'] ?? 0;
        $toCall = $phase === 'betting' ? max(0, $currentBet - $me->round_bet) : 0;
        $myTurn = $phase === 'betting' && ($state['actor'] ?? null) === $me->id;
        $canRaise = $myTurn && $this->canRaise($room, $me, $players) && $me->chips > $toCall;
        $awards = collect($state['pots'] ?? [])->flatMap(fn ($pot) => $pot['awards']);

        return [
            'declarations' => $state['declarations'] ?? [],
            'can_declare' => $phase === 'declaration' && $me->in_hand && ! $me->folded && ! isset($state['declarations'][$me->id]),
            'phase' => $phase, 'actor' => $state['actor'] ?? null, 'dealer' => $state['dealer'] ?? null,
            'pot' => $players->sum('committed'), 'ante' => self::ANTE, 'current_bet' => $currentBet,
            'to_call' => $toCall, 'min_raise_to' => $this->minimumRaiseTo(['current_bet' => $currentBet, 'min_raise' => $state['min_raise'] ?? self::MIN_BET]),
            'max_raise_to' => $me->round_bet + $me->chips, 'can_raise' => $canRaise,
            'can_all_in' => $myTurn && ($me->chips <= $toCall || $canRaise),
            'my_turn' => $myTurn, 'pots' => $state['pots'] ?? [], 'refunds' => $state['refunds'] ?? [],
            'payouts' => $awards->groupBy('player_id')->map(fn ($items) => $items->sum('amount'))->all(),
            'turn_deadline' => $state['turn_deadline'] ?? null, 'server_time' => now()->timestamp,
            'timeout_events' => $state['timeout_events'] ?? [],
            'player_actions' => $state['player_actions'] ?? [],
            'last_action' => $state['last_action'] ?? null, 'uncontested' => $state['uncontested'] ?? false,
        ];
    }
}
