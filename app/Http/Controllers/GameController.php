<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Models\Room;
use App\Services\BettingGame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GameController extends Controller
{
    public function create(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:24']);

        return DB::transaction(function () use ($request, $data) {
            do {
                $code = Str::upper(Str::random(6));
            } while (Room::where('code', $code)->exists());
            $room = Room::create(['code' => $code]);
            $player = $room->players()->create(['name' => $data['name'], 'token' => Str::random(64), 'is_host' => true]);
            $request->session()->put('player_'.$code, $player->token);

            return response()->json(['code' => $code], 201);
        });
    }

    public function matchmake(Request $request, BettingGame $game)
    {
        $data = $request->validate(['name' => 'required|string|max:24']);

        return DB::transaction(function () use ($request, $data, $game) {
            DB::table('matchmaking_locks')->where('id', 1)->lockForUpdate()->first();
            $previous = Room::where('code', $request->session()->get('matchmaking_room', ''))->lockForUpdate()->first();
            if ($previous && $previous->players()->where('token', $request->session()->get('player_'.$previous->code, ''))->exists()) {
                $previous->players()->where('token', $request->session()->get('player_'.$previous->code))->update(['queue_seen_at' => now()]);

                return ['code' => $previous->code];
            }
            $room = null;
            foreach (Room::where('is_public', true)->where('status', 'waiting')->orderBy('id')->lockForUpdate()->get() as $candidate) {
                $this->pruneQueue($candidate);
                if ($candidate->players()->count() < 3) {
                    $room = $candidate;
                    break;
                }
            }
            if (! $room) {
                do {
                    $code = Str::upper(Str::random(6));
                } while (Room::where('code', $code)->exists());
                $room = Room::create(['code' => $code, 'is_public' => true]);
            }
            $player = $room->players()->create([
                'name' => $data['name'], 'token' => Str::random(64),
                'is_host' => ! $room->players()->exists(), 'queue_seen_at' => now(),
            ]);
            $request->session()->put('player_'.$room->code, $player->token);
            $request->session()->put('matchmaking_room', $room->code);
            if ($room->players()->count() === 3) {
                $game->start($room);
                $room->revision++;
                $room->save();
            }

            return ['code' => $room->code];
        });
    }

    private function pruneQueue(Room $room): void
    {
        foreach ($room->players()->where('queue_seen_at', '<', now()->subSeconds(90))->get() as $player) {
            $player->delete();
        }
        if (! $room->players()->where('is_host', true)->exists()) {
            $room->players()->orderBy('id')->first()?->update(['is_host' => true]);
        }
    }

    public function join(Request $request, string $code)
    {
        $data = $request->validate(['name' => 'required|string|max:24']);

        return DB::transaction(function () use ($request, $code, $data) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            if ($room->players()->where('token', $request->session()->get('player_'.$code, ''))->exists()) {
                return ['code' => $code];
            }
            abort_if($room->is_public, 409, 'Per questo tavolo usa l’abbinamento automatico.');
            abort_if($room->status !== 'waiting', 409, 'La partita è già iniziata.');
            abort_if($room->players()->count() >= 8, 409, 'La stanza è piena: massimo 8 giocatori.');
            $player = $room->players()->create(['name' => $data['name'], 'token' => Str::random(64)]);
            $request->session()->put('player_'.$code, $player->token);

            return ['code' => $code];
        });
    }

    private function member(Request $request, Room $room): Player
    {
        $player = $room->players()->where('token', $request->session()->get('player_'.$room->code, ''))->firstOrFail();
        DB::table('participations')->where('player_id', $player->id)
            ->where('last_seen_at', '<', now()->subSeconds(30))->update(['last_seen_at' => now()]);

        return $player;
    }

    public function state(Request $request, string $code, BettingGame $game)
    {
        return DB::transaction(function () use ($request, $code, $game) {
            // Read a consistent room/players snapshot so a concurrent new deal cannot leak hands.
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            if ($room->is_public && $room->status === 'waiting') {
                $me->update(['queue_seen_at' => now()]);
                $this->pruneQueue($room);
                $me->refresh();
            }
            $game->expireTurn($room);
            $me->refresh();
            $seated = $room->players()->orderBy('id')->get();
            $visible = array_slice($room->board ?? [], 0, $room->revealed);
            $values = array_column($visible, 'value');
            $showdown = $room->status === 'finished' && $room->revealed === 4;
            $players = $seated->map(function ($p) use ($room, $me, $game, $values, $showdown) {
                $hand = $p->hand ?? [];
                $remaining = array_filter($hand, fn ($c) => ! in_array($c['value'], $values, true));
                $canSee = $p->id === $me->id || ($showdown && $p->in_hand && ! $p->folded);

                return [
                    'id' => $p->id, 'name' => $p->name, 'host' => $p->is_host,
                    'count' => count($remaining), 'hand' => $canSee ? $hand : null,
                    'total' => $canSee && $p->in_hand ? $game->score($room, $p) : null,
                    'bingo' => $showdown && $p->in_hand && ! $p->folded && $game->isBingo($room, $p),
                    'chips' => $p->chips, 'committed' => $p->committed, 'round_bet' => $p->round_bet,
                    'folded' => $p->folded, 'in_hand' => $p->in_hand,
                    'all_in' => $room->status === 'playing' && $p->in_hand && ! $p->folded && $p->chips === 0,
                ];
            });
            $eligible = $seated->filter(fn ($p) => $p->in_hand && ! $p->folded);
            $winners = $showdown ? $game->winners($room, $eligible) : null;

            return response()->json([
                'is_public' => $room->is_public, 'code' => $code, 'status' => $room->status, 'me' => $me->id,
                'board' => $visible, 'revealed' => $room->revealed, 'players' => $players,
                'winners' => $winners, 'hand_number' => $room->hand_number, 'revision' => $room->revision,
                'betting' => $game->publicBetting($room, $me, $seated),
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    public function action(Request $request, string $code, BettingGame $game)
    {
        $data = $request->validate(['action' => 'required|in:start,reveal,reset']);

        return DB::transaction(function () use ($request, $code, $data, $game) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            abort_unless($me->is_host, 403, 'Solo chi ha creato la stanza può gestire il tavolo.');
            match ($data['action']) {
                'start' => $game->start($room),
                'reveal' => $game->reveal($room, $request->integer('expected_revealed', -1)),
                'reset' => $game->reset($room),
            };
            if ($room->is_public && $data['action'] === 'reset' && $room->players()->where('chips', '>', 0)->count() >= 3) {
                $game->start($room);
            }
            $room->revision++;
            $room->save();

            return ['ok' => true];
        });
    }

    public function bet(Request $request, string $code, BettingGame $game)
    {
        $data = $request->validate([
            'action' => 'required|in:check,call,raise,fold,all_in',
            'amount' => 'nullable|integer|min:1|max:2147483647',
            'expected_revision' => 'required|integer|min:0',
        ]);

        return DB::transaction(function () use ($request, $code, $data, $game) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            if ($game->expireTurn($room)) {
                return response()->json(['message' => 'Tempo scaduto: il giocatore ha passato automaticamente.'], 409);
            }
            abort_unless($room->revision === (int) $data['expected_revision'], 409, 'Il tavolo è cambiato. Controlla la puntata e riprova.');
            $game->bet($room, $me, $data['action'], isset($data['amount']) ? (int) $data['amount'] : null);
            $room->revision++;
            $room->save();

            return ['ok' => true];
        });
    }

    public function declare(Request $request, string $code, BettingGame $game)
    {
        $data = $request->validate(['choice' => 'required|in:min,max']);

        return DB::transaction(function () use ($request, $code, $data, $game) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            $game->declare($room, $me, $data['choice']);
            $room->revision++;
            $room->save();

            return ['ok' => true];
        });
    }

    public function leave(Request $request, string $code)
    {
        return DB::transaction(function () use ($request, $code) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            abort_unless($room->status === 'waiting', 409, 'Puoi lasciare il tavolo al termine della partita.');
            $host = $me->is_host;
            $me->delete();
            if (! $room->players()->exists()) {
                $room->delete();
            } elseif ($host) {
                $room->players()->orderBy('id')->first()->update(['is_host' => true]);
            }
            $request->session()->forget('player_'.$code);
            if ($request->session()->get('matchmaking_room') === $code) {
                $request->session()->forget('matchmaking_room');
            }

            return ['ok' => true];
        });
    }
}
