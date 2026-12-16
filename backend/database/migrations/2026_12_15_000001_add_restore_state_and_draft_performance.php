<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive only: two nullable columns, no backfill.
     *
     * `voided_state` remembers what the plan day said before a workout was voided, so that restoring it puts
     * back exactly that and not a guess. `draft_performance` keeps sets a user entered and then unticked; it is
     * a holding place that no calculation reads.
     */
    public function up(): void
    {
        Schema::table('workout_sessions', function (Blueprint $table) {
            $table->json('voided_state')->nullable();
        });

        Schema::table('workout_plan_exercises', function (Blueprint $table) {
            $table->json('draft_performance')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workout_sessions', fn (Blueprint $table) => $table->dropColumn('voided_state'));
        Schema::table('workout_plan_exercises', fn (Blueprint $table) => $table->dropColumn('draft_performance'));
    }
};
