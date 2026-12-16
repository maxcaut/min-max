<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Player extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'hand'];

    protected function casts(): array
    {
        return ['hand' => 'array', 'is_host' => 'boolean', 'chips' => 'integer', 'committed' => 'integer', 'round_bet' => 'integer', 'folded' => 'boolean', 'in_hand' => 'boolean'];
    }
}
