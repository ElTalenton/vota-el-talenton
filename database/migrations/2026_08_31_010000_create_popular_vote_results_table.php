<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('popular_vote_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('voting_window_id')
                ->unique('popular_vote_results_window_unique')
                ->constrained('voting_windows', indexName: 'popular_vote_results_window_foreign')
                ->restrictOnDelete();
            $table->timestampTz('computed_at');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('popular_vote_results');
    }
};
