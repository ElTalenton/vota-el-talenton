<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voting_windows', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key')->unique('voting_windows_event_key_unique');
            $table->timestampTz('opens_at')->nullable();
            $table->timestampTz('closes_at')->nullable();
            $table->string('timezone', 64)->default('Atlantic/Canary');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voting_windows');
    }
};
