<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('club_players', function (Blueprint $table) {
            $table->id();
            $table->foreignId('club_id')->constrained('clubs')->cascadeOnDelete();
            // Nullable: set when the player was imported from a SportArena team.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->unsignedTinyInteger('jersey_number');
            $table->string('position', 3); // GK CB LB RB CDM CM CAM LW RW ST (validated in the API)
            $table->unsignedTinyInteger('pace')->default(50);
            $table->unsignedTinyInteger('shooting')->default(50);
            $table->unsignedTinyInteger('passing')->default(50);
            $table->unsignedTinyInteger('defending')->default(50);
            $table->unsignedTinyInteger('physical')->default(50);
            $table->unsignedTinyInteger('overall_rating')->default(50);
            $table->timestamps();

            $table->unique(['club_id', 'jersey_number']);
            $table->index(['club_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('club_players');
    }
};
