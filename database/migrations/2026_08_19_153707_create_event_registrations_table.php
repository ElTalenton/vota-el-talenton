<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key');
            $table->string('full_name');
            $table->string('email');
            $table->string('phone');
            $table->string('email_identity_hash');
            $table->boolean('photo_video_consent');
            $table->boolean('newsletter_opt_in');
            $table->timestamps();

            $table->unique(['event_key', 'email_identity_hash'], 'event_registrations_event_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_registrations');
    }
};
