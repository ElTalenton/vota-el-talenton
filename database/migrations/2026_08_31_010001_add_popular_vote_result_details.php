<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('popular_vote_results', function (Blueprint $table): void {
            $table->string('status', 16);
            $table->foreignId('winner_project_id')
                ->nullable()
                ->constrained('projects', indexName: 'popular_vote_results_winner_project_foreign')
                ->restrictOnDelete();
            $table->unsignedBigInteger('total_valid_votes');
            $table->timestampTz('window_closed_at');
            $table->foreignId('computed_by_user_id')
                ->constrained('users', indexName: 'popular_vote_results_computed_by_user_foreign')
                ->restrictOnDelete();
            $table->boolean('is_published')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->foreignId('published_by_user_id')
                ->nullable()
                ->constrained('users', indexName: 'popular_vote_results_published_by_user_foreign')
                ->restrictOnDelete();
        });

        Schema::create('popular_vote_result_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('popular_vote_result_id')
                ->constrained('popular_vote_results', indexName: 'popular_vote_result_entries_result_foreign')
                ->restrictOnDelete();
            $table->foreignId('project_id')
                ->constrained('projects', indexName: 'popular_vote_result_entries_project_foreign')
                ->restrictOnDelete();
            $table->unsignedBigInteger('vote_count');
            $table->string('project_name_snapshot');
            $table->string('team_name_snapshot');
            $table->string('island_snapshot');
            $table->string('slug_snapshot');

            $table->unique(
                ['popular_vote_result_id', 'project_id'],
                'popular_vote_result_entries_result_project_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('popular_vote_result_entries');

        Schema::table('popular_vote_results', function (Blueprint $table): void {
            $table->dropForeign('popular_vote_results_winner_project_foreign');
            $table->dropForeign('popular_vote_results_computed_by_user_foreign');
            $table->dropForeign('popular_vote_results_published_by_user_foreign');
            $table->dropColumn([
                'status',
                'winner_project_id',
                'total_valid_votes',
                'window_closed_at',
                'computed_by_user_id',
                'is_published',
                'published_at',
                'published_by_user_id',
            ]);
        });
    }
};
