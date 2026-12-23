<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 64);
            $table->uuid('verification_public_id')->nullable();
            $table->char('email_hash', 64)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('event_type', 'security_events_type_index');
            $table->index('verification_public_id', 'security_events_public_id_index');
            $table->index('created_at', 'security_events_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
