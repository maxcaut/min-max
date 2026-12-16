<?php

namespace App\Http\Controllers;

use App\Models\Player;
use App\Models\Room;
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

    public function join(Request $request, string $code)
    {
        $data = $request->validate(['name' => 'required|string|max:24']);

        return DB::transaction(function () use ($request, $code, $data) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            if ($room->players()->where('token', $request->session()->get('player_'.$code, ''))->exists()) {
                return ['code' => $code];
            }
            abort_if($room->status !== 'waiting', 409, 'La partita è già iniziata.');
            abort_if($room->players()->count() >= 8, 409, 'La stanza è piena: massimo 8 giocatori.');
            $player = $room->players()->create(['name' => $data['name'], 'token' => Str::random(64)]);
            $request->session()->put('player_'.$code, $player->token);

            return ['code' => $code];
        });
    }

    private function member(Request $request, Room $room): Player
    {
        return $room->players()->where('token', $request->session()->get('player_'.$room->code, ''))->firstOrFail();
    }

    public function state(Request $request, string $code)
    {
        $room = Room::where('code', $code)->firstOrFail();
        $me = $this->member($request, $room);
        $board = $room->board ?? [];
        $visible = array_slice($board, 0, $room->revealed);
        $values = array_column($visible, 'value');
        $base = array_sum($values);
        $players = $room->players()->orderBy('id')->get()->map(function ($p) use ($room, $me, $values, $base, $board) {
            $hand = $p->hand ?? [];
            $remaining = array_values(array_filter($hand, fn ($c) => ! in_array($c['value'], $values, true)));
            $a = array_column($hand, 'value');
            $b = array_column($board, 'value');
            sort($a);
            sort($b);
            $finished = $room->status === 'finished';

            return ['id' => $p->id, 'name' => $p->name, 'host' => $p->is_host, 'count' => count($remaining), 'hand' => ($p->id === $me->id || $finished) ? $hand : null, 'total' => ($p->id === $me->id || $finished) ? $base + array_sum(array_column($remaining, 'value')) : null, 'bingo' => $finished && count($a) === 3 && $a === $b];
        });
        $winners = null;
        if ($room->status === 'finished') {
            $bingo = $players->where('bingo', true)->pluck('id')->values();
            $winners = ['bingo' => $bingo, 'min' => $bingo->isNotEmpty() ? [] : $players->where('total', $players->min('total'))->pluck('id')->values(), 'max' => $bingo->isNotEmpty() ? [] : $players->where('total', $players->max('total'))->pluck('id')->values()];
        }

        return response()->json(['code' => $code, 'status' => $room->status, 'me' => $me->id, 'board' => $visible, 'revealed' => $room->revealed, 'players' => $players, 'winners' => $winners])->header('Cache-Control', 'no-store, private');
    }

    public function action(Request $request, string $code)
    {
        $data = $request->validate(['action' => 'required|in:start,reveal,reset']);

        return DB::transaction(function () use ($request, $code, $data) {
            $room = Room::where('code', $code)->lockForUpdate()->firstOrFail();
            $me = $this->member($request, $room);
            abort_unless($me->is_host, 403, 'Solo chi ha creato la stanza può gestire il tavolo.');
            if ($data['action'] === 'start') {
                abort_unless($room->status === 'waiting', 409, 'La partita è già iniziata.');
                abort_if($room->players()->count() < 2, 422, 'Servono almeno 2 giocatori.');
                $deck = [];
                foreach (['denari', 'coppe', 'spade', 'bastoni'] as $suit) {
                    foreach (range(2, 11) as $value) {
                        $deck[] = ['suit' => $suit, 'value' => $value];
                    }
                } shuffle($deck);
                $room->board = array_splice($deck, 0, 3);
                $room->revealed = 0;
                $room->status = 'playing';
                foreach ($room->players as $p) {
                    $p->update(['hand' => array_splice($deck, 0, 3)]);
                }
            } elseif ($data['action'] === 'reveal') {
                abort_unless($room->status === 'playing', 409, 'Non ci sono carte da scoprire.');
                abort_unless($request->integer('expected_revealed', -1) === $room->revealed, 409, 'Il tavolo è cambiato. Riprova.');
                $room->revealed++;
                if ($room->revealed === 3) {
                    $room->status = 'finished';
                }
            } else {
                abort_unless($room->status === 'finished', 409, 'Completa prima la partita.');
                $room->status = 'waiting';
                $room->revealed = 0;
                $room->board = null;
                $room->players()->update(['hand' => null]);
            }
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

            return ['ok' => true];
        });
    }
}
