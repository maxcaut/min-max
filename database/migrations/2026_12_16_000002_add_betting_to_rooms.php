<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->json('betting')->nullable();
            $table->unsignedInteger('hand_number')->default(0);
            $table->unsignedInteger('revision')->default(0);
        });
        Schema::table('players', function (Blueprint $table) {
            $table->unsignedInteger('chips')->default(1000);
            $table->unsignedInteger('committed')->default(0);
            $table->unsignedInteger('round_bet')->default(0);
            $table->boolean('folded')->default(false);
            $table->boolean('in_hand')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('players', fn (Blueprint $table) => $table->dropColumn(['chips', 'committed', 'round_bet', 'folded', 'in_hand']));
        Schema::table('rooms', fn (Blueprint $table) => $table->dropColumn(['betting', 'hand_number', 'revision']));
    }
};
