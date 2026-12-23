<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voting_window_id')
                ->constrained('voting_windows', indexName: 'votes_window_foreign')
                ->restrictOnDelete();
            $table->foreignId('project_id')
                ->constrained('projects', indexName: 'votes_project_foreign')
                ->restrictOnDelete();
            $table->char('voter_identity_hash', 64);
            $table->foreignId('verification_id');
            $table->foreign(
                ['verification_id', 'voting_window_id'],
                'votes_verification_window_foreign',
            )
                ->references(['id', 'voting_window_id'])
                ->on('vote_verifications')
                ->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(
                ['voting_window_id', 'voter_identity_hash'],
                'votes_window_identity_unique',
            );
            $table->unique('verification_id', 'votes_verification_unique');
            $table->index('project_id', 'votes_project_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('votes');
    }
};
