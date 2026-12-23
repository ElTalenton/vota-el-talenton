<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->addPostgresInvariants(),
            'sqlite' => $this->addSqliteInvariants(),
            default => throw new RuntimeException('Popular vote result invariants require PostgreSQL or SQLite.'),
        };
    }

    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->dropPostgresInvariants(),
            'sqlite' => $this->dropSqliteInvariants(),
            default => throw new RuntimeException('Popular vote result invariants require PostgreSQL or SQLite.'),
        };
    }

    private function addPostgresInvariants(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE popular_vote_results
                ADD CONSTRAINT popular_vote_results_state_check
                CHECK (
                    (status = 'decided' AND winner_project_id IS NOT NULL)
                    OR (status IN ('tied', 'empty') AND winner_project_id IS NULL)
                ),
                ADD CONSTRAINT popular_vote_results_publication_check
                CHECK (
                    (
                        is_published = false
                        AND published_at IS NULL
                        AND published_by_user_id IS NULL
                    )
                    OR (
                        is_published = true
                        AND status = 'decided'
                        AND published_at IS NOT NULL
                        AND published_by_user_id IS NOT NULL
                    )
                );

            CREATE FUNCTION popular_vote_results_block_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Calculated popular vote results cannot be deleted';
                END IF;

                IF
                    NEW.voting_window_id IS DISTINCT FROM OLD.voting_window_id
                    OR NEW.status IS DISTINCT FROM OLD.status
                    OR NEW.winner_project_id IS DISTINCT FROM OLD.winner_project_id
                    OR NEW.total_valid_votes IS DISTINCT FROM OLD.total_valid_votes
                    OR NEW.window_closed_at IS DISTINCT FROM OLD.window_closed_at
                    OR NEW.computed_at IS DISTINCT FROM OLD.computed_at
                    OR NEW.computed_by_user_id IS DISTINCT FROM OLD.computed_by_user_id
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'Calculated popular vote results are immutable';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER popular_vote_results_immutable_trigger
            BEFORE UPDATE OR DELETE ON popular_vote_results
            FOR EACH ROW EXECUTE FUNCTION popular_vote_results_block_mutation();

            CREATE FUNCTION popular_vote_result_entries_block_mutation()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'Popular vote result entries are immutable';
            END;
            $$;

            CREATE TRIGGER popular_vote_result_entries_immutable_trigger
            BEFORE UPDATE OR DELETE ON popular_vote_result_entries
            FOR EACH ROW EXECUTE FUNCTION popular_vote_result_entries_block_mutation();
            SQL);
    }

    private function dropPostgresInvariants(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS popular_vote_result_entries_immutable_trigger ON popular_vote_result_entries;
            DROP FUNCTION IF EXISTS popular_vote_result_entries_block_mutation();
            DROP TRIGGER IF EXISTS popular_vote_results_immutable_trigger ON popular_vote_results;
            DROP FUNCTION IF EXISTS popular_vote_results_block_mutation();
            ALTER TABLE popular_vote_results
                DROP CONSTRAINT IF EXISTS popular_vote_results_publication_check,
                DROP CONSTRAINT IF EXISTS popular_vote_results_state_check;
            SQL);
    }

    private function addSqliteInvariants(): void
    {
        DB::unprepared(<<<'SQL'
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

    private function dropSqliteInvariants(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS popular_vote_result_entries_immutable_delete_trigger;
            DROP TRIGGER IF EXISTS popular_vote_result_entries_immutable_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_immutable_delete_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_immutable_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_state_update_trigger;
            DROP TRIGGER IF EXISTS popular_vote_results_state_insert_trigger;
            SQL);
    }
};
