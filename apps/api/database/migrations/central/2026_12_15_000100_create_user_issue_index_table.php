<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| CENTRAL — what a citizen's own reports look like from outside any one
| municipality (HW-E30-F03-T01, docs/12 §4.3 and §14).
|
| A report lives in the database of the municipality it is about. One account
| can report in several, and PostgreSQL cannot join across databases (D-014),
| so "My reports" has nowhere to read from unless something central keeps a
| list. This is that list: one row per report, written by the outbox drain
| (docs/12 §4.3), never by a request handler.
|
| It is a CACHE of tenant rows, and is treated as one:
|
|  * The tenant is the truth. A disagreement is resolved by re-reading the
|    tenant, which is what `hw:issues:reindex` does.
|  * Nothing is authorised from here. The detail endpoint opens the owning
|    municipality and checks `reporter_user_id` there, because a stale central
|    row must never be what decides who may read a report.
|  * Losing it entirely costs a reindex, not data.
|
| Why `title` is copied in, when copying a citizen's own words into central is
| exactly what D-014 tells us not to do with tenant content: a list of reports
| that cannot say what any of them was about is not a list anybody can use,
| and the alternative — opening every municipality the person has reported in,
| on every page load — is the cross-tenant fan-out that docs/12 §4.4
| prohibits outright. The copy is bounded by the same CHECK the tenant column
| has, it is the person's own text about their own report, and it is removed
| with the account (`user_id` cascades) and with the report (the drain deletes
| the row when the municipality unlinks the reporter).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_issue_index', function (Blueprint $table): void {
            /*
             * The primary key is (tenant_id, issue_id), per docs/12 §14: the
             * issue id is unique only within its own municipality's database,
             * so neither column identifies a report on its own. There is no
             * surrogate id, because every reader of this table either knows
             * the pair or is looking the row up by public_id.
             */
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('issue_id')->comment('tenant ref: issues.id in that municipality');

            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();

            /*
             * Unique across every municipality, not only within one: the first
             * four characters are the tenant key's prefix, which central
             * already keeps unique (tenants_key_prefix_unique). A duplicate
             * here would mean two municipalities issuing the same tracking
             * code, which is the thing that index exists to prevent.
             */
            $table->string('public_id', 15)->unique();

            /*
             * restrictOnDelete, as user_wards has it and for the same reason:
             * a ward is closed by a restructure, never deleted, so a DELETE
             * means something has gone wrong and taking a citizen's report
             * list with it would make that worse.
             */
            $table->foreignUuid('ward_id')->constrained('admin_units')->restrictOnDelete();

            $table->text('title');
            $table->string('language', 5);
            $table->string('moderation_state', 20);
            $table->string('lifecycle_status', 30);

            $table->timestampTz('submitted_at');

            /*
             * Written from the tenant row's own updated_at, not from now():
             * the list is ordered by it, and ordering by when the drain
             * happened to run would reshuffle a citizen's list every time the
             * index was rebuilt.
             */
            $table->timestampTz('updated_at');

            $table->primary(['tenant_id', 'issue_id']);
        });

        /*
         * The one query this table exists for: one citizen's reports, newest
         * first, across every municipality. Descending in the index because
         * that is the only direction the screen asks for.
         */
        DB::statement(<<<'SQL'
            CREATE INDEX user_issue_index_by_user
                ON user_issue_index (user_id, updated_at DESC)
            SQL);

        /*
         * The same CHECKs the tenant's issues table carries, so a drain that
         * wrote nonsense is refused here rather than discovered on a screen.
         * Kept literal rather than generated from the enums: a migration is a
         * record of what the database accepted on the day it ran.
         */
        DB::statement(<<<'SQL'
            ALTER TABLE user_issue_index
                ADD CONSTRAINT user_issue_index_public_id_format
                    CHECK (public_id ~ '^[0-9a-f]{4}-[0-9A-HJKMNP-TV-Z]{10}$'),
                ADD CONSTRAINT user_issue_index_title_length
                    CHECK (char_length(title) BETWEEN 5 AND 120),
                ADD CONSTRAINT user_issue_index_language_check
                    CHECK (language IN ('ne', 'en', 'other')),
                ADD CONSTRAINT user_issue_index_moderation_state_check
                    CHECK (moderation_state IN
                        ('pending', 'approved', 'rejected', 'needs_review', 'flagged', 'archived')),
                ADD CONSTRAINT user_issue_index_lifecycle_status_check
                    CHECK (lifecycle_status IN
                        ('open', 'community_confirmed', 'reported_to_authority',
                         'acknowledged', 'in_progress', 'resolved'))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_issue_index');
    }
};
