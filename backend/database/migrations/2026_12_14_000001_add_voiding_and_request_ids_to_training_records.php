<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive only: two nullable columns on each table, no backfill, no existing value rewritten.
     * `voided_at` marks a record the user removed (kept for audit, ignored everywhere else);
     * `client_request_id` lets a retried save be recognised instead of stored twice.
     */
    public function up(): void
    {
        foreach (['workout_sessions', 'activity_logs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('voided_at')->nullable();
                $table->uuid('client_request_id')->nullable();
                $table->unique(['user_id', 'client_request_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['workout_sessions', 'activity_logs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['user_id', 'client_request_id']);
                $table->dropColumn(['voided_at', 'client_request_id']);
            });
        }
    }
};
