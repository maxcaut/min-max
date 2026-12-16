<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Player extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'hand'];

    protected static function booted(): void
    {
        static::created(function (Player $player) {
            DB::table('participations')->insert([
                'player_id' => $player->id, 'room_id' => $player->room_id, 'name' => $player->name,
                'joined_at' => $player->created_at, 'last_seen_at' => $player->created_at,
            ]);
        });
        static::deleting(function (Player $player) {
            DB::table('participations')->where('player_id', $player->id)
                ->update(['left_at' => now(), 'last_seen_at' => now()]);
        });
    }

    protected function casts(): array
    {
        return ['hand' => 'array', 'is_host' => 'boolean', 'chips' => 'integer', 'committed' => 'integer', 'round_bet' => 'integer', 'folded' => 'boolean', 'in_hand' => 'boolean'];
    }
}
