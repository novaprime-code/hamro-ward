<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| CENTRAL — what a member of staff has declared, and what they may not touch
| (docs/05 §9, docs/01 §8.2, D-002, HW-E13-F01-T04).
|
| Student volunteers are expected to help, and many student organisations in
| Nepal are party-affiliated. The platform's answer is not to exclude them —
| D-002 opens outreach, documents, translation and field checks to everyone —
| but to keep the two restricted roles, verification and moderation, honest:
| a declaration on file for anyone holding one, and an approval by an
| affiliated person confirmed by someone of a different affiliation or none.
|
| Both tables are CENTRAL because a person's affiliation is a fact about the
| person, not about a municipality, and the D-002 checks have to hold in every
| tenant at once (docs/12 §11.5, §15).
|
| WHY THE DETAILS ARE ENCRYPTED AND THE COLUMN IS text: a party membership is
| about the most sensitive thing this system stores about anyone, and it is
| collected only so that roles can be assigned fairly. Laravel's `encrypted`
| casts produce a ciphertext string, so the column is text rather than the
| jsonb docs/05 §9 names — the shape is enforced in the model, and a database
| that cannot read the value cannot index or filter on it either. That is the
| intended trade: nothing here is meant to be queryable.
|
| `has_affiliation` stays in the clear on purpose. It is the only part the
| system needs to reason about (does this approval need a second pair of
| eyes?), and encrypting a boolean that is then decrypted on every moderation
| decision would buy nothing.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliation_declarations', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            /*
             * One declaration per person, replaced in place when it changes.
             * A history of what somebody declared and later withdrew is not
             * something this project should hold: D-002 collects this for
             * role assignment, and the audit trail records that a
             * declaration changed without keeping the old contents.
             */
            $table->uuid('staff_user_id')->unique();
            $table->boolean('has_affiliation');
            $table->text('details')->nullable();
            $table->timestampTz('declared_at')->useCurrent();
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampsTz();

            $table->foreign('staff_user_id')->references('id')->on('staff_users')->cascadeOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('staff_users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE affiliation_declarations
                ADD CONSTRAINT affiliation_declarations_details_match_answer
                    CHECK ((has_affiliation AND details IS NOT NULL)
                        OR (NOT has_affiliation AND details IS NULL)),
                ADD CONSTRAINT affiliation_declarations_review_is_paired
                    CHECK ((reviewed_by IS NULL) = (reviewed_at IS NULL)),
                ADD CONSTRAINT affiliation_declarations_reviewed_after_declared
                    CHECK (reviewed_at IS NULL OR reviewed_at >= declared_at)
            SQL);

        /*
         * A recusal says "not this one": a party, a person, or a ward and the
         * municipality around it that this member of staff must not moderate
         * or verify. D-002 rule 4 — nobody acts on content about their own
         * party, candidates or relatives — and the relatives are the reason
         * this is a list rather than something derived from the declaration.
         * An affiliation can be inferred; a cousin standing for office cannot.
         */
        Schema::create('recusals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('staff_user_id');
            $table->string('scope', 20);
            $table->uuid('scope_id');
            $table->text('reason')->nullable();
            $table->uuid('created_by');
            $table->timestampTz('created_at')->useCurrent();

            $table->foreign('staff_user_id')->references('id')->on('staff_users')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('staff_users')->restrictOnDelete();

            /*
             * Every check is "has this person been recused from any of these
             * subjects?", so the index leads with the person and carries the
             * pair being matched.
             */
            $table->index(['staff_user_id', 'scope', 'scope_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE recusals
                ADD CONSTRAINT recusals_scope_check
                    CHECK (scope IN ('party', 'person', 'admin_unit'))
            SQL);

        /*
         * The same subject recused twice for the same person is a duplicate,
         * not a stronger recusal.
         */
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX recusals_one_per_subject
                ON recusals (staff_user_id, scope, scope_id)
            SQL);

        $this->grantRuntimeRoles();
    }

    public function down(): void
    {
        Schema::dropIfExists('recusals');
        Schema::dropIfExists('affiliation_declarations');
    }

    /**
     * The backup role deliberately gets nothing here.
     *
     * Everything else in this database is readable by it, because a backup
     * that cannot read a table cannot restore it. These two are the exception
     * agreed by docs/05 §9 — readable only by operator_admin — and a nightly
     * dump that carries every volunteer's party membership to wherever dumps
     * are kept is exactly the leak this encryption is for. The ciphertext
     * would survive the trip; `has_affiliation` would not need to.
     */
    private function grantRuntimeRoles(): void
    {
        $grants = [
            'tenancy.roles.app' => [
                'affiliation_declarations' => 'SELECT, INSERT, UPDATE, DELETE',
                'recusals' => 'SELECT, INSERT, DELETE',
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
