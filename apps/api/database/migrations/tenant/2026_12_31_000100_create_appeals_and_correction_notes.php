<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| TENANT — answering the person who wrote in (docs/05 §8, FR-ISS-15,
| FR-COR-03; HW-E15-F02).
|
| `issue_appeals`: a reporter saying a refusal was a mistake. One per report.
| `refused_by` is who took part in that refusal, written down when the appeal
| arrives, so "somebody else has to look" does not depend on comparing
| timestamps in the decision log later.
|
| `correction_notes`: the public "corrected on" line, in both languages.
|
| `corrections.reply_sent_at`: when the sender was told. The address they left
| is erased in the same write, because telling them was its only purpose.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_appeals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('issue_id')->unique('issue_appeals_one_per_report')->constrained('issues');
            $table->foreignUuid('moderation_item_id')->constrained('moderation_items');
            $table->text('message');
            $table->jsonb('refused_by')->comment('central refs: staff_users.id');
            $table->timestampTz('created_at');

            $table->index('moderation_item_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE issue_appeals
                ADD CONSTRAINT issue_appeals_message_length
                    CHECK (char_length(message) BETWEEN 1 AND 1000)
        SQL);

        Schema::create('correction_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('correction_id')->unique('correction_notes_one_per_correction')->constrained('corrections');

            // Copied from the correction: the public pages ask by record.
            $table->string('subject_type', 20);
            $table->uuid('subject_id');

            $table->text('summary_ne');
            $table->text('summary_en');
            $table->uuid('written_by')->comment('central ref: staff_users.id');
            $table->timestampsTz();

            $table->index(['subject_type', 'subject_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE correction_notes
                ADD CONSTRAINT correction_notes_subject_type_check
                    CHECK (subject_type IN ('admin_unit', 'person')),
                ADD CONSTRAINT correction_notes_summary_length
                    CHECK (char_length(summary_ne) BETWEEN 1 AND 300
                       AND char_length(summary_en) BETWEEN 1 AND 300)
        SQL);

        Schema::table('corrections', function (Blueprint $table): void {
            $table->timestampTz('reply_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('corrections', function (Blueprint $table): void {
            $table->dropColumn('reply_sent_at');
        });
        Schema::dropIfExists('correction_notes');
        Schema::dropIfExists('issue_appeals');
    }
};
