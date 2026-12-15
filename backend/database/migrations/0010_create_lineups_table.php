<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lineups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained('clubs')->cascadeOnDelete();
            $table->string('name');
            $table->string('formation', 10); // 4-3-3 | 4-4-2 | 3-5-2
            $table->json('slots');           // {"0": club_player_id, ..., "10": club_player_id}
            $table->boolean('is_active')->default(false);
            $table->timestamps();

            $table->index(['club_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lineups');
    }
};
