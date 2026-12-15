<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // performance_metrics: one row per (user, sport); sport_id NULL = overall row across all sports.
        Schema::create('performance_metrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedSmallInteger('sport_id')->nullable();
            $table->unsignedInteger('matches_played')->default(0);
            $table->unsignedInteger('wins')->default(0);
            $table->unsignedInteger('goals_or_points')->default(0);
            $table->float('avg_pace_min_per_km')->nullable();
            $table->float('weekly_distance_km')->default(0);
            $table->integer('elo_rating')->default(1000);
            $table->timestamp('updated_at')->useCurrent();
            $table->unique(['user_id', 'sport_id'], 'uq_performance_metrics_user_sport');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('cascade');
        });

        Schema::create('workouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedSmallInteger('sport_id');
            $table->date('workout_date');
            $table->string('workout_type', 20);
            $table->integer('duration_minutes');
            $table->float('distance_km')->nullable();
            $table->integer('calories')->nullable();
            $table->integer('avg_heart_rate')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'workout_date'], 'ix_workouts_user_date');
            $table->index(['user_id', 'sport_id', 'workout_date'], 'ix_workouts_user_sport_date');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('restrict');
        });

        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedSmallInteger('sport_id');
            $table->string('title', 150);
            $table->string('target_metric', 30);
            $table->float('current_value')->default(0);
            $table->float('target_value');
            $table->date('deadline');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index(['user_id', 'status'], 'ix_goals_user_status');
            $table->index(['user_id', 'sport_id', 'status'], 'ix_goals_user_sport_status');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('restrict');
        });

        // Integrity rules (PostgreSQL only; matches the rest of the schema, which already needs pgsql).
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX uq_performance_metrics_user_overall ON performance_metrics (user_id) WHERE sport_id IS NULL');
            DB::statement("ALTER TABLE workouts ADD CONSTRAINT ck_workouts_type CHECK (workout_type IN ('easy','long','interval','strength','match'))");
            DB::statement('ALTER TABLE workouts ADD CONSTRAINT ck_workouts_duration CHECK (duration_minutes > 0)');
            DB::statement('ALTER TABLE workouts ADD CONSTRAINT ck_workouts_distance CHECK (distance_km IS NULL OR distance_km > 0)');
            DB::statement("ALTER TABLE goals ADD CONSTRAINT ck_goals_metric CHECK (target_metric IN ('distance_km','target_pace','weekly_sessions','target_time_min'))");
            DB::statement("ALTER TABLE goals ADD CONSTRAINT ck_goals_status CHECK (status IN ('active','completed','expired'))");
            DB::statement('ALTER TABLE goals ADD CONSTRAINT ck_goals_target_positive CHECK (target_value > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('goals');
        Schema::dropIfExists('workouts');
        Schema::dropIfExists('performance_metrics');
    }
};
