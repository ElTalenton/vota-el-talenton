<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('popular_vote_results', function (Blueprint $table): void {
            $table->timestampTz('unpublished_at')->nullable();
            $table->foreignId('unpublished_by_user_id')
                ->nullable()
                ->constrained('users', indexName: 'popular_vote_results_unpublished_by_user_foreign')
                ->restrictOnDelete();
        });

        // Laravel rebuilds SQLite tables for this additive alteration, which removes
        // the existing snapshot-invariant triggers. Restore their prior definitions
        // before this migration is considered complete.
        if (DB::getDriverName() === 'sqlite') {
            $this->restoreSqlitePopularResultTriggers();
        }

        Schema::create('result_publication_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('popular_vote_result_id')
                ->nullable()
                ->constrained('popular_vote_results', indexName: 'result_publication_audits_popular_result_foreign')
                ->restrictOnDelete();
            $table->foreignId('final_event_result_id')
                ->nullable()
                ->constrained('final_event_results', indexName: 'result_publication_audits_final_result_foreign')
                ->restrictOnDelete();
            $table->string('action', 16);
            $table->foreignId('actor_user_id')
                ->constrained('users', indexName: 'result_publication_audits_actor_user_foreign')
                ->restrictOnDelete();
            $table->timestampTz('occurred_at');
        });

        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                ALTER TABLE result_publication_audits
                    ADD CONSTRAINT result_publication_audits_subject_check
                    CHECK ((popular_vote_result_id IS NULL) <> (final_event_result_id IS NULL)),
                    ADD CONSTRAINT result_publication_audits_action_check
                    CHECK (action IN ('published', 'unpublished'));

                CREATE FUNCTION result_publication_audits_block_mutation()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    RAISE EXCEPTION 'Result publication audits are immutable';
                END;
                $$;

                CREATE TRIGGER result_publication_audits_immutable_trigger
                BEFORE UPDATE OR DELETE ON result_publication_audits
                FOR EACH ROW EXECUTE FUNCTION result_publication_audits_block_mutation();
                SQL),
            'sqlite' => DB::unprepared(<<<'SQL'
                CREATE TRIGGER result_publication_audits_insert_trigger
                BEFORE INSERT ON result_publication_audits
                FOR EACH ROW
                WHEN NOT (
                    (NEW.popular_vote_result_id IS NULL) <> (NEW.final_event_result_id IS NULL)
                    AND NEW.action IN ('published', 'unpublished')
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Incoherent result publication audit');
                END;

                CREATE TRIGGER result_publication_audits_immutable_update_trigger
                BEFORE UPDATE ON result_publication_audits
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'Result publication audits are immutable');
                END;

                CREATE TRIGGER result_publication_audits_immutable_delete_trigger
                BEFORE DELETE ON result_publication_audits
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(ABORT, 'Result publication audits are immutable');
                END;
                SQL),
            default => throw new RuntimeException('Result publication audits require PostgreSQL or SQLite.'),
        };
    }

    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS result_publication_audits_immutable_trigger ON result_publication_audits;
                DROP FUNCTION IF EXISTS result_publication_audits_block_mutation();
                SQL),
            'sqlite' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS result_publication_audits_immutable_delete_trigger;
                DROP TRIGGER IF EXISTS result_publication_audits_immutable_update_trigger;
                DROP TRIGGER IF EXISTS result_publication_audits_insert_trigger;
                SQL),
            default => null,
        };

        Schema::dropIfExists('result_publication_audits');

        Schema::table('popular_vote_results', function (Blueprint $table): void {
            $table->dropForeign('popular_vote_results_unpublished_by_user_foreign');
            $table->dropColumn(['unpublished_at', 'unpublished_by_user_id']);
        });

        if (DB::getDriverName() === 'sqlite') {
            $this->restoreSqlitePopularResultTriggers();
        }
    }

    private function restoreSqlitePopularResultTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS popular_vote_result_entries_immutable_delete_trigger;
            DROP TRIGGER IF EXISTS popular_vote_result_entries_immutable_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_immutable_delete_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_immutable_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_state_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_state_insert_trigger;

            CREATE TRIGGER popular_vote_results_state_insert_trigger
            BEFORE INSERT ON popular_vote_results
            FOR EACH ROW
            WHEN NOT (
                (
                    (NEW.status = 'decided' AND NEW.winner_project_id IS NOT NULL)
                    OR (NEW.status IN ('tied', 'empty') AND NEW.winner_project_id IS NULL)
                )
                AND
                (
                    (
                        NEW.is_published = 0
                        AND NEW.published_at IS NULL
                        AND NEW.published_by_user_id IS NULL
                    )
                    OR (
                        NEW.is_published = 1
                        AND NEW.status = 'decided'
                        AND NEW.published_at IS NOT NULL
                        AND NEW.published_by_user_id IS NOT NULL
                    )
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'Incoherent popular vote result state');
            END;

            CREATE TRIGGER popular_vote_results_state_update_trigger
            BEFORE UPDATE ON popular_vote_results
            FOR EACH ROW
            WHEN NOT (
                (
                    (NEW.status = 'decided' AND NEW.winner_project_id IS NOT NULL)
                    OR (NEW.status IN ('tied', 'empty') AND NEW.winner_project_id IS NULL)
                )
                AND
                (
                    (
                        NEW.is_published = 0
                        AND NEW.published_at IS NULL
                        AND NEW.published_by_user_id IS NULL
                    )
                    OR (
                        NEW.is_published = 1
                        AND NEW.status = 'decided'
                        AND NEW.published_at IS NOT NULL
                        AND NEW.published_by_user_id IS NOT NULL
                    )
                )
            )
            BEGIN
                SELECT RAISE(ABORT, 'Incoherent popular vote result state');
            END;

            CREATE TRIGGER popular_vote_results_immutable_update_trigger
            BEFORE UPDATE ON popular_vote_results
            FOR EACH ROW
            WHEN
                NEW.voting_window_id IS NOT OLD.voting_window_id
                OR NEW.status IS NOT OLD.status
                OR NEW.winner_project_id IS NOT OLD.winner_project_id
                OR NEW.total_valid_votes IS NOT OLD.total_valid_votes
                OR NEW.window_closed_at IS NOT OLD.window_closed_at
                OR NEW.computed_at IS NOT OLD.computed_at
                OR NEW.computed_by_user_id IS NOT OLD.computed_by_user_id
                OR NEW.created_at IS NOT OLD.created_at
            BEGIN
                SELECT RAISE(ABORT, 'Calculated popular vote results are immutable');
            END;

            CREATE TRIGGER popular_vote_results_immutable_delete_trigger
            BEFORE DELETE ON popular_vote_results
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Calculated popular vote results cannot be deleted');
            END;

            CREATE TRIGGER popular_vote_result_entries_immutable_update_trigger
            BEFORE UPDATE ON popular_vote_result_entries
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Popular vote result entries are immutable');
            END;

            CREATE TRIGGER popular_vote_result_entries_immutable_delete_trigger
            BEFORE DELETE ON popular_vote_result_entries
            FOR EACH ROW
            BEGIN
                SELECT RAISE(ABORT, 'Popular vote result entries cannot be deleted');
            END;
            SQL);
    }
};
