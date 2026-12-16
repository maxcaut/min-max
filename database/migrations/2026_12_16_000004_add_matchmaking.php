<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->boolean('is_public')->default(false)->index();
        });
        Schema::table('players', function (Blueprint $table) {
            $table->timestamp('queue_seen_at')->nullable();
        });
        // A persistent mutex also serializes matchmaking when the queue is empty.
        Schema::create('matchmaking_locks', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
        });
        DB::table('matchmaking_locks')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('matchmaking_locks');
        Schema::table('players', fn (Blueprint $table) => $table->dropColumn('queue_seen_at'));
        Schema::table('rooms', fn (Blueprint $table) => $table->dropColumn('is_public'));
    }
};
