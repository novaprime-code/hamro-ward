<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| TENANT — what readers say about a published report (docs/05 §6.5,
| FR-ISS-13, FR-ISS-14; HW-E11-F03-T02, HW-E11-F04).
|
| `content_flags`: "this should not be here", with a reason. A moderator reads
| it; nothing is hidden by a flag alone.
|
| `issue_confirmations`: "I see this too". Only the count is ever shown.
|
| Neither table has a user column, and that is deliberate rather than
| missing: both acts need no account, and a list of which citizen agreed with
| which complaint about their ward office is a list nobody should hold. What
| tells one client from another is the rotating fingerprint reports already
| use (docs/12 §12.3).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_flags', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            // Polymorphic, so no foreign key — as moderation_items has none.
            $table->string('subject_type', 20);
            $table->uuid('subject_id');

            /*
             * The piece of work this flag is part of. Several readers may
             * flag one report; they are one question for a moderator, so
             * they share one item. Null only inside the transaction that
             * writes the first flag of an item, which names that flag.
             */
            $table->foreignUuid('moderation_item_id')->nullable()->constrained('moderation_items');

            $table->string('reason', 20);
            $table->text('details')->nullable();
            $table->string('client_fingerprint', 128);
            $table->string('state', 20)->default('pending');
            $table->timestampsTz();

            // One client, one flag per report: a second tap says nothing new.
            $table->unique(['subject_type', 'subject_id', 'client_fingerprint'], 'content_flags_once_per_client');
            $table->index(['moderation_item_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE content_flags
                ADD CONSTRAINT content_flags_subject_type_check
                    CHECK (subject_type IN ('issue')),
                ADD CONSTRAINT content_flags_reason_check
                    CHECK (reason IN ('inaccurate', 'personal_data', 'abusive', 'spam', 'other')),
                ADD CONSTRAINT content_flags_state_check
                    CHECK (state IN ('pending', 'approved', 'rejected', 'needs_review', 'flagged', 'archived')),
                ADD CONSTRAINT content_flags_details_length
                    CHECK (details IS NULL OR char_length(details) BETWEEN 1 AND 1000),
                ADD CONSTRAINT content_flags_other_is_explained
                    CHECK (reason <> 'other' OR details IS NOT NULL)
        SQL);

        Schema::create('issue_confirmations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('issue_id')->constrained('issues');
            $table->string('client_fingerprint', 128);
            $table->timestampTz('created_at');

            $table->unique(['issue_id', 'client_fingerprint'], 'issue_confirmations_once_per_client');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_confirmations');
        Schema::dropIfExists('content_flags');
    }
};
