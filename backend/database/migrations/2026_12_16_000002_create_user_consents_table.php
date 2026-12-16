<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each account has acknowledged, by document and version. Append-only history: a new version is a new row, the
 * old one stays. No IP address or device data is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('document', 40);
            $table->string('version', 40);
            // The language the text was shown in when it was accepted.
            $table->string('locale', 5);
            // registration | prompt
            $table->string('source', 20);
            $table->timestamp('accepted_at');
            $table->timestamps();

            $table->unique(['user_id', 'document', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_consents');
    }
};
