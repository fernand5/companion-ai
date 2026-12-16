<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onboarding state, and two validated profile choices onboarding collects.
 *
 * The default for `onboarding_status` is `completed`: every account that exists when this runs, and any account created
 * by code that does not mention onboarding, is never sent through it. Only registration sets `pending`.
 * The two profile columns are nullable JSON; no existing value changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // pending | in_progress | completed | skipped
            $table->string('onboarding_status', 12)->default('completed');
            $table->unsignedTinyInteger('onboarding_step')->default(0);
        });

        Schema::table('fitness_profiles', function (Blueprint $table) {
            // Validated codes only (see App\Services\Fitness\ProfileChoices).
            $table->json('limitations')->nullable();
            $table->json('preferred_activities')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fitness_profiles', fn (Blueprint $table) => $table->dropColumn(['limitations', 'preferred_activities']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['onboarding_status', 'onboarding_step']));
    }
};
