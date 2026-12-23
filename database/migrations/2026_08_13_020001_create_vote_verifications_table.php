<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vote_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voting_window_id')
                ->constrained('voting_windows', indexName: 'vote_verifications_window_foreign')
                ->restrictOnDelete();
            $table->uuid('public_id');
            $table->char('email_hash', 64);
            $table->text('email_encrypted')->nullable();
            $table->text('flow_token_hash')->nullable();
            $table->text('code_hash')->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('used_at')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('resend_count')->default(0);
            $table->unsignedInteger('code_generation')->default(1);
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $table->char('delivery_claim_token', 64)->nullable();
            $table->timestampTz('delivery_claimed_at')->nullable();
            $table->timestampTz('last_sent_at');
            $table->timestampsTz();

            $table->unique('public_id', 'vote_verifications_public_id_unique');
            $table->unique(
                ['id', 'voting_window_id'],
                'vote_verifications_id_window_unique',
            );
            $table->unique(
                ['voting_window_id', 'email_hash', 'active_slot'],
                'vote_verifications_active_unique',
            );
            $table->index('email_hash', 'vote_verifications_email_hash_index');
            $table->index('voting_window_id', 'vote_verifications_window_index');
            $table->index('expires_at', 'vote_verifications_expires_at_index');
            $table->index(
                ['expires_at', 'verified_at', 'used_at'],
                'vote_verifications_state_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vote_verifications');
    }
};
