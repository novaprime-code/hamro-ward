<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| TENANT — the moderation queue and its decisions (docs/05 §8.1–8.2,
| FR-MOD-01..06, HW-E14-F01-T01).
|
| `issues` already carries a `moderation_state`. This is not a second copy of
| that: the item is the WORK — which queue it is in, who it is assigned to,
| when it is due, whether it needs two pairs of eyes — and `state` mirrors the
| subject so that one query can list a queue without joining to four kinds of
| subject. The subject's column stays the truth; every write to one writes the
| other in the same transaction (ModerationStateMachine).
|
| One item per subject (UNIQUE), so a report cannot be queued twice and a
| retry cannot create a second row to decide twice.
|
| `assigned_to` and `actor_staff_id` name CENTRAL staff accounts and carry no
| foreign key, for the same reason `issues.reporter_user_id` does not:
| PostgreSQL cannot reference across databases (docs/12 §13). Staff are
| central because one person moderates several municipalities.
|
| `moderation_decisions` IS THE STATE. Who proposed what, and whether it is
| still waiting for a second pair of eyes, is not a column on the item — it is
| the latest `request_second_approval` row and whatever answers it. A
| denormalised "awaiting approval by X" column would be a second place for the
| same fact, and the one that drifts.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moderation_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('subject_type', 20);
            $table->uuid('subject_id');
            $table->string('queue', 20);
            $table->string('state', 20)->default('pending');

            /*
             * An escalation a person sets: this item needs two pairs of eyes
             * whoever decides it, affiliated or not.
             *
             * D-002 rule 3 — an affiliated person's decision needs confirming
             * — does NOT depend on this column; it depends on the DECIDER's
             * declaration, which the state machine reads directly. This flag
             * is for the item that is sensitive in itself: a report that
             * clearly concerns a sitting official, where a single moderator's
             * word should not be the end of it even if nobody involved has
             * declared anything.
             *
             * Nothing sets it automatically, on purpose. Guessing it from the
             * text would mean matching names, and a name in Nepal is written
             * several ways across Devanagari and Latin — a matcher loose
             * enough to catch the variants flags half the queue, and one
             * tight enough to be quiet misses the case it exists for. A rule
             * that is wrong in either direction is worse than a moderator
             * ticking a box, because it looks like it is working.
             */
            $table->boolean('is_restricted')->default(false);

            $table->uuid('ward_id')->nullable();
            $table->smallInteger('priority')->default(0);
            $table->uuid('assigned_to')->nullable()->comment('central ref: staff_users.id');
            $table->timestampTz('due_at')->nullable();
            $table->timestampsTz();

            $table->foreign('ward_id')->references('id')->on('admin_units')->nullOnDelete();

            /*
             * The queue as a moderator reads it (FR-MOD-01, FR-MOD-05): one
             * queue, open items first, oldest due first. The partial index
             * keeps the decided ones out of the hot path — a municipality's
             * decided items only ever grow.
             */
            $table->index(['queue', 'state', 'due_at']);
            $table->index(['ward_id', 'state']);
            $table->index(['assigned_to', 'state']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE moderation_items
                ADD CONSTRAINT moderation_items_subject_type_check
                    CHECK (subject_type IN ('issue', 'correction', 'content_flag', 'promise_evidence')),
                ADD CONSTRAINT moderation_items_queue_check
                    CHECK (queue IN ('issues', 'corrections', 'flags', 'evidence')),
                ADD CONSTRAINT moderation_items_state_check
                    CHECK (state IN ('pending', 'approved', 'rejected', 'needs_review', 'flagged', 'archived')),
                ADD CONSTRAINT moderation_items_one_per_subject
                    UNIQUE (subject_type, subject_id)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX moderation_items_open_queue
                ON moderation_items (queue, due_at)
                WHERE state IN ('pending', 'needs_review', 'flagged')
            SQL);

        Schema::create('moderation_decisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('moderation_item_id');
            $table->string('decision', 30);

            /*
             * What a `request_second_approval` row proposes, and null on
             * every other kind of row.
             *
             * Without it the log would not say what the second person is
             * being asked to confirm — "approve" and "reject for spam" are
             * both proposals, and a `confirm` that followed could mean
             * either. Writing the proposal down makes the trail readable on
             * its own, which is the whole point of keeping it.
             */
            $table->string('proposes', 30)->nullable();

            $table->string('reason_code', 40)->nullable();
            $table->text('note')->nullable();
            $table->uuid('actor_staff_id')->comment('central ref: staff_users.id');
            $table->timestampTz('created_at')->useCurrent();

            /*
             * restrictOnDelete, not cascade. A decided item is the record of
             * what was decided about a report; deleting the item to make its
             * decisions disappear is the one thing this table exists to stop.
             */
            $table->foreign('moderation_item_id')->references('id')->on('moderation_items')->restrictOnDelete();

            $table->index(['moderation_item_id', 'created_at']);
            $table->index(['actor_staff_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE moderation_decisions
                ADD CONSTRAINT moderation_decisions_decision_check
                    CHECK (decision IN (
                        'approve', 'reject', 'needs_review', 'flag', 'archive',
                        'request_second_approval', 'confirm', 'decline_confirmation'
                    )),
                ADD CONSTRAINT moderation_decisions_proposes_check
                    CHECK (proposes IS NULL OR proposes IN ('approve', 'reject', 'archive')),
                ADD CONSTRAINT moderation_decisions_proposal_is_paired
                    CHECK ((decision = 'request_second_approval') = (proposes IS NOT NULL)),
                ADD CONSTRAINT moderation_decisions_reason_code_check
                    CHECK (reason_code IS NULL OR reason_code IN (
                        'accuses_named_person', 'personal_data', 'spam', 'duplicate',
                        'outside_ward_scope', 'unsafe_content', 'not_a_civic_issue', 'other'
                    )),
                ADD CONSTRAINT moderation_decisions_refusals_need_a_reason
                    CHECK (
                        decision NOT IN ('reject', 'flag', 'decline_confirmation')
                        AND proposes IS DISTINCT FROM 'reject'
                        OR reason_code IS NOT NULL
                    ),
                ADD CONSTRAINT moderation_decisions_note_length
                    CHECK (note IS NULL OR char_length(note) <= 2000)
            SQL);

        /*
         * Append-only, like audit_events and issue_status_events. A decision
         * is somebody's act at a moment, and the whole value of the record is
         * that it cannot be tidied up afterwards (FR-MOD-02, FR-AUD).
         */
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION moderation_decisions_append_only() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'moderation_decisions is append-only: % is not allowed', TG_OP;
            END
            $$;

            CREATE TRIGGER moderation_decisions_no_update_or_delete
                BEFORE UPDATE OR DELETE ON moderation_decisions
                FOR EACH ROW EXECUTE FUNCTION moderation_decisions_append_only();

            CREATE TRIGGER moderation_decisions_no_truncate
                BEFORE TRUNCATE ON moderation_decisions
                FOR EACH STATEMENT EXECUTE FUNCTION moderation_decisions_append_only();
            SQL);

        /*
         * A ward must be a ward of this municipality, the same check issues
         * gets. An item filed against the municipality itself has no ward,
         * which is why NULL passes.
         */
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION moderation_items_validate_ward() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.ward_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM admin_units WHERE id = NEW.ward_id AND level = 'ward'
                ) THEN
                    RAISE EXCEPTION 'moderation_items: ward_id % is not a ward of this municipality', NEW.ward_id
                        USING ERRCODE = 'foreign_key_violation';
                END IF;

                RETURN NEW;
            END
            $$;

            CREATE TRIGGER moderation_items_ward_is_ward
                BEFORE INSERT OR UPDATE OF ward_id ON moderation_items
                FOR EACH ROW EXECUTE FUNCTION moderation_items_validate_ward();
            SQL);

        $this->grantRuntimeRoles();
    }

    public function down(): void
    {
        Schema::dropIfExists('moderation_decisions');
        Schema::dropIfExists('moderation_items');

        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS moderation_decisions_append_only() CASCADE;
            DROP FUNCTION IF EXISTS moderation_items_validate_ward() CASCADE;
            SQL);
    }

    private function grantRuntimeRoles(): void
    {
        $grants = [
            'tenancy.roles.app' => [
                'moderation_items' => 'SELECT, INSERT, UPDATE',
                // No UPDATE and no DELETE: the trigger refuses them anyway,
                // and a grant that implies otherwise is a misleading grant.
                'moderation_decisions' => 'SELECT, INSERT',
            ],
            'tenancy.roles.backup' => [
                'moderation_items' => 'SELECT',
                'moderation_decisions' => 'SELECT',
            ],
        ];

        foreach ($grants as $key => $tables) {
            $role = trim((string) config($key, ''));

            if ($role === '') {
                continue;
            }

            if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
                throw new InvalidArgumentException("config({$key}) is not a valid PostgreSQL role name: {$role}");
            }

            foreach ($tables as $table => $grant) {
                DB::unprepared(<<<SQL
                    DO \$\$
                    BEGIN
                        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$role}') THEN
                            EXECUTE format('REVOKE ALL ON TABLE {$table} FROM %I', '{$role}');
                            EXECUTE format('GRANT {$grant} ON TABLE {$table} TO %I', '{$role}');
                        END IF;
                    END
                    \$\$;
                    SQL);
            }
        }
    }
};
