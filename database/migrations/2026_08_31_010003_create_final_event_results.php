<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_event_results', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key')->unique('final_event_results_event_key_unique');
            $table->foreignId('winner_project_id')
                ->constrained('projects', indexName: 'final_event_results_winner_project_foreign')
                ->restrictOnDelete();
            $table->foreignId('popular_vote_result_id')
                ->nullable()
                ->constrained('popular_vote_results', indexName: 'final_event_results_popular_result_foreign')
                ->restrictOnDelete();
            $table->string('project_name_snapshot');
            $table->string('team_name_snapshot');
            $table->string('island_snapshot');
            $table->string('slug_snapshot');
            $table->timestampTz('announced_at');
            $table->boolean('is_published')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->foreignId('published_by_user_id')
                ->nullable()
                ->constrained('users', indexName: 'final_event_results_published_by_user_foreign')
                ->restrictOnDelete();
            $table->timestampTz('unpublished_at')->nullable();
            $table->foreignId('unpublished_by_user_id')
                ->nullable()
                ->constrained('users', indexName: 'final_event_results_unpublished_by_user_foreign')
                ->restrictOnDelete();
            $table->timestampsTz();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE final_event_results
                    ADD CONSTRAINT final_event_results_publication_check
                    CHECK (
                        (is_published = false OR (published_at IS NOT NULL AND published_by_user_id IS NOT NULL))
                        AND (unpublished_at IS NULL) = (unpublished_by_user_id IS NULL)
                    );

                CREATE FUNCTION final_event_results_block_mutation()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Final event results cannot be deleted';
                    END IF;

                    IF
                        NEW.event_key IS DISTINCT FROM OLD.event_key
                        OR NEW.winner_project_id IS DISTINCT FROM OLD.winner_project_id
                        OR NEW.popular_vote_result_id IS DISTINCT FROM OLD.popular_vote_result_id
                        OR NEW.project_name_snapshot IS DISTINCT FROM OLD.project_name_snapshot
                        OR NEW.team_name_snapshot IS DISTINCT FROM OLD.team_name_snapshot
                        OR NEW.island_snapshot IS DISTINCT FROM OLD.island_snapshot
                        OR NEW.slug_snapshot IS DISTINCT FROM OLD.slug_snapshot
                        OR NEW.announced_at IS DISTINCT FROM OLD.announced_at
                        OR NEW.created_at IS DISTINCT FROM OLD.created_at
                    THEN
                        RAISE EXCEPTION 'Final event results are immutable';
                    END IF;

                    RETURN NEW;
                END;
                $$;

                CREATE TRIGGER final_event_results_immutable_trigger
                BEFORE UPDATE OR DELETE ON final_event_results
                FOR EACH ROW EXECUTE FUNCTION final_event_results_block_mutation();
                SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER final_event_results_state_insert_trigger
                BEFORE INSERT ON final_event_results
                FOR EACH ROW
                WHEN NOT (
                    (NEW.is_published = 0 OR (NEW.published_at IS NOT NULL AND NEW.published_by_user_id IS NOT NULL))
                    AND (NEW.unpublished_at IS NULL) = (NEW.unpublished_by_user_id IS NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Incoherent final event result state');
                END;

                CREATE TRIGGER final_event_results_state_update_trigger
                BEFORE UPDATE ON final_event_results
                FOR EACH ROW
                WHEN NOT (
                    (NEW.is_published = 0 OR (NEW.published_at IS NOT NULL AND NEW.published_by_user_id IS NOT NULL))
                    AND (NEW.unpublished_at IS NULL) = (NEW.unpublished_by_user_id IS NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Incoherent final event result state');
                END;

                CREATE TRIGGER final_event_results_immutable_update_trigger
                BEFORE UPDATE ON final_event_results
                FOR EACH ROW
                WHEN
                    NEW.event_key IS NOT OLD.event_key
                    OR NEW.winner_project_id IS NOT OLD.winner_project_id
                    OR NEW.popular_vote_result_id IS NOT OLD.popular_vote_result_id
                    OR NEW.project_name_snapshot IS NOT OLD.project_name_snapshot
                    OR NEW.team_name_snapshot IS NOT OLD.team_name_snapshot
                    OR NEW.island_snapshot IS NOT OLD.island_snapshot
                    OR NEW.slug_snapshot IS NOT OLD.slug_snapshot
                    OR NEW.announced_at IS NOT OLD.announced_at
                    OR NEW.created_at IS NOT OLD.created_at
                BEGIN
                    SELECT RAISE(ABORT, 'Final event results are immutable');
                END;

                CREATE TRIGGER final_event_results_immutable_delete_trigger
                BEFORE DELETE ON final_event_results
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'Final event results cannot be deleted');
                END;
                SQL);
        }
    }

    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS final_event_results_immutable_trigger ON final_event_results;
                DROP FUNCTION IF EXISTS final_event_results_block_mutation();
                SQL),
            'sqlite' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS final_event_results_immutable_delete_trigger;
                DROP TRIGGER IF EXISTS final_event_results_immutable_update_trigger;
                DROP TRIGGER IF EXISTS final_event_results_state_update_trigger;
                DROP TRIGGER IF EXISTS final_event_results_state_insert_trigger;
                SQL),
            default => null,
        };

        Schema::dropIfExists('final_event_results');
    }
};
