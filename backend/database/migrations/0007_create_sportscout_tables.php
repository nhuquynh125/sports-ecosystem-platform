<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('athlete_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();          // one athlete profile per user
            $table->unsignedTinyInteger('age');
            $table->string('gender', 10)->nullable();
            $table->float('height_cm')->nullable();
            $table->float('weight_kg')->nullable();
            $table->float('sprint_100m_sec')->nullable();             // lower is better
            $table->float('run_5km_min')->nullable();                 // lower is better
            $table->float('vertical_jump_cm')->nullable();
            $table->float('agility_sec')->nullable();                 // lower is better
            $table->unsignedTinyInteger('endurance_level')->nullable(); // 1-10
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        Schema::create('benchmarks', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('sport_id');
            $table->string('metric_name', 50);
            $table->float('mean_value');
            $table->float('std_dev');
            $table->float('weight')->default(1);
            $table->boolean('lower_is_better')->default(false);
            $table->timestamps();
            $table->unique(['sport_id', 'metric_name']);
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('cascade');
        });

        Schema::create('scouting_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('athlete_profile_id');
            $table->float('overall_score');                           // 0-100
            $table->json('percentile_breakdown');
            $table->json('strengths');
            $table->json('weaknesses');
            $table->json('recommended_sports');
            $table->timestamps();
            $table->index(['athlete_profile_id', 'id']);
            $table->foreign('athlete_profile_id')->references('id')->on('athlete_profiles')->onDelete('cascade');
        });

        Schema::create('watchlists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coach_id');
            $table->unsignedBigInteger('athlete_profile_id');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['coach_id', 'athlete_profile_id']);
            $table->foreign('coach_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('athlete_profile_id')->references('id')->on('athlete_profiles')->onDelete('cascade');
        });

        // Seeded reference exemplars per sport: the training set of the KNN recommender.
        Schema::create('sport_reference_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('sport_id');
            $table->float('height_cm')->nullable();
            $table->float('weight_kg')->nullable();
            $table->float('sprint_100m_sec')->nullable();
            $table->float('run_5km_min')->nullable();
            $table->float('vertical_jump_cm')->nullable();
            $table->float('agility_sec')->nullable();
            $table->float('endurance_level')->nullable();
            $table->timestamps();
            $table->index('sport_id');
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('cascade');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE athlete_profiles ADD CONSTRAINT ck_athlete_profiles_endurance CHECK (endurance_level IS NULL OR endurance_level BETWEEN 1 AND 10)');
            DB::statement('ALTER TABLE benchmarks ADD CONSTRAINT ck_benchmarks_std CHECK (std_dev > 0)');
            DB::statement('ALTER TABLE scouting_reports ADD CONSTRAINT ck_scouting_reports_score CHECK (overall_score BETWEEN 0 AND 100)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sport_reference_profiles');
        Schema::dropIfExists('watchlists');
        Schema::dropIfExists('scouting_reports');
        Schema::dropIfExists('benchmarks');
        Schema::dropIfExists('athlete_profiles');
    }
};
