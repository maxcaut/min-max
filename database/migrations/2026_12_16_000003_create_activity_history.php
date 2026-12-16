<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('room_id')->unique();
            $table->string('code', 6);
            $table->timestamp('created_at');
        });
        Schema::create('participations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('player_id')->unique();
            $table->unsignedBigInteger('room_id')->index();
            $table->string('name', 24);
            $table->timestamp('joined_at')->index();
            $table->timestamp('last_seen_at');
            $table->timestamp('left_at')->nullable();
            $table->unsignedInteger('hands_played')->default(0);
        });
        Schema::create('hand_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('room_id')->index();
            $table->unsignedInteger('number');
            $table->timestamp('started_at')->index();
            $table->unique(['room_id', 'number']);
        });
        DB::table('rooms')->orderBy('id')->each(function ($room) {
            DB::table('room_history')->insert(['room_id' => $room->id, 'code' => $room->code, 'created_at' => $room->created_at]);
        });
        DB::table('players')->orderBy('id')->each(function ($player) {
            DB::table('participations')->insert(['player_id' => $player->id, 'room_id' => $player->room_id, 'name' => $player->name, 'joined_at' => $player->created_at, 'last_seen_at' => $player->created_at]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hand_history');
        Schema::dropIfExists('participations');
        Schema::dropIfExists('room_history');
    }
};
