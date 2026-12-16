<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an account has been confirmed as an adult, restricted as a minor, or neither (no row).
 *
 * Additive: no existing row is touched, so every account that exists today simply has no status, which the application
 * reads as "age not confirmed" (no AI) rather than guessing. Nothing here deletes, rewrites or re-parents a user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_age_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // adult | minor | supervised_child. The last two are set only by an operator command.
            $table->string('status', 20);
            // Year only, never a birth date. Null when an operator classified the account without asking.
            $table->unsignedSmallInteger('birth_year')->nullable();
            // registration | self_attested | operator
            $table->string('source', 20);
            $table->timestamp('confirmed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_age_statuses');
    }
};
