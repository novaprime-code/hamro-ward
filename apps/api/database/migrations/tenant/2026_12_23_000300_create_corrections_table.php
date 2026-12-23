<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| TENANT — correction requests (docs/05 §8.3, FR-COR-02, HW-E15-F01-T01).
|
| "There is a mistake on this page." A correction is not a report: a report is
| a problem in a ward that the ward office should fix, and a correction is a
| problem in what this platform says, which only the platform can fix. They
| share a queue mechanism and nothing else, which is why this is its own table
| and its own queue (`corrections`) rather than another `issues` category.
|
| TENANT, not central, because the moderation queue is per municipality and
| the people who can act on a correction are that municipality's moderators
| (FR-MOD-01). A correction about a page that belongs to no municipality --
| About, the privacy notice, the landing page -- therefore has nowhere to go
| here, and the form asks the reader which municipality the mistake is in
| rather than inventing a central queue for the handful of pages that are
| about the platform itself (`D-094`).
|
| `subject_type`/`subject_id` are "resolved from the page when possible"
| (§8.3) and are nullable because often it is not: `page_url` is always
| recorded and is what a moderator actually opens. Resolution is done from the
| URL by the server, never taken from the submitter — a subject id a stranger
| could choose would point a moderator at an unrelated record.
|
| No foreign key on `subject_id` for the same reason `moderation_items` has
| none: the subject may be an issue or a ward here, and could later be a
| person, who is central, and PostgreSQL cannot reference across databases
| (docs/12 §13).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corrections', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            // The tracking code, same shape as a report's: four characters of
            // the tenant key and ten Crockford base32, so a code read out
            // over the phone names its municipality without a lookup.
            $table->string('public_id', 15)->unique();

            $table->text('page_url');
            $table->string('subject_type', 20)->nullable();
            $table->uuid('subject_id')->nullable();

            $table->text('message');
            $table->text('suggested_source_url')->nullable();

            /*
             * Central refs, no foreign key (docs/12 §13). Null when the
             * person was not signed in, which is allowed and expected: a
             * reader who spots a wrong phone number should not have to make
             * an account to say so.
             */
            $table->uuid('reporter_user_id')->nullable()->comment('central ref: users.id');

            /*
             * Encrypted, and only ever filled in by somebody with no account
             * (§8.3). A signed-in correction already has an address central
             * can reach, so storing a second copy of one here would put a
             * contact detail in a municipality's database for no gain.
             */
            $table->text('reporter_contact')->nullable();

            $table->string('client_fingerprint', 128);

            $table->string('state', 20)->default('pending');
            $table->text('resolution_note')->nullable();

            $table->timestampsTz();

            // The two questions asked of this table: the moderator's "what is
            // waiting", and the rate limiter's "how many has this client sent".
            $table->index(['state', 'created_at']);
            $table->index(['client_fingerprint', 'created_at']);
            $table->index(['reporter_user_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE corrections
                ADD CONSTRAINT corrections_public_id_format
                    CHECK (public_id ~ '^[0-9a-f]{4}-[0-9A-HJKMNP-TV-Z]{10}$'),
                ADD CONSTRAINT corrections_state_check
                    CHECK (state IN ('pending', 'approved', 'rejected', 'needs_review', 'flagged', 'archived')),
                ADD CONSTRAINT corrections_subject_is_paired
                    CHECK ((subject_type IS NULL) = (subject_id IS NULL)),
                ADD CONSTRAINT corrections_message_length
                    CHECK (char_length(message) BETWEEN 1 AND 2000)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('corrections');
    }
};
