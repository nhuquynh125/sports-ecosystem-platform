<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('training_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedSmallInteger('sport_id');
            $table->unsignedBigInteger('goal_id')->nullable();
            $table->string('goal_description', 255);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedTinyInteger('total_weeks');
            $table->text('ai_explanation');
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['user_id', 'status'], 'ix_training_plans_user_status');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('sport_id')->references('id')->on('sports')->onDelete('restrict');
            $table->foreign('goal_id')->references('id')->on('goals')->onDelete('set null');
        });

        Schema::create('training_plan_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('training_plan_id');
            $table->unsignedTinyInteger('week_number');
            $table->unsignedTinyInteger('day_of_week'); // 1=Mon .. 7=Sun
            $table->string('session_type', 20); // easy, long, interval, rest
            $table->float('target_distance_km')->nullable();
            $table->integer('target_duration_min')->default(0);
            $table->float('target_pace')->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('workout_id')->nullable();
            $table->timestamps();

            $table->unique(['training_plan_id', 'week_number', 'day_of_week'], 'uq_plan_week_day');
            $table->index(['training_plan_id', 'week_number'], 'ix_plan_details_week');
            $table->foreign('training_plan_id')->references('id')->on('training_plans')->onDelete('cascade');
            $table->foreign('workout_id')->references('id')->on('workouts')->onDelete('set null');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE training_plans ADD CONSTRAINT ck_training_plans_weeks CHECK (total_weeks BETWEEN 1 AND 52)");
            DB::statement("ALTER TABLE training_plans ADD CONSTRAINT ck_training_plans_status CHECK (status IN ('active','completed','paused','archived'))");
            DB::statement("ALTER TABLE training_plan_details ADD CONSTRAINT ck_plan_details_dow CHECK (day_of_week BETWEEN 1 AND 7)");
            DB::statement("ALTER TABLE training_plan_details ADD CONSTRAINT ck_plan_details_type CHECK (session_type IN ('easy','long','interval','rest'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('training_plan_details');
        Schema::dropIfExists('training_plans');
    }
};
