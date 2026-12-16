<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Room extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['board' => 'array', 'revealed' => 'integer', 'betting' => 'array', 'hand_number' => 'integer', 'revision' => 'integer'];
    }

    public function players()
    {
        return $this->hasMany(Player::class);
    }
}
