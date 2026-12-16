<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Room extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'board' => 'array', 'revealed' => 'integer', 'betting' => 'array', 'hand_number' => 'integer', 'revision' => 'integer'];
    }

    protected static function booted(): void
    {
        static::created(function (Room $room) {
            DB::table('room_history')->insert([
                'room_id' => $room->id, 'code' => $room->code, 'created_at' => $room->created_at,
            ]);
        });
    }

    public function players()
    {
        return $this->hasMany(Player::class);
    }
}
