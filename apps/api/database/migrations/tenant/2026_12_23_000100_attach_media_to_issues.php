<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| TENANT — a photograph belongs to a report (HW-E12-F01-T03; FR-MED-03).
|
| The media table arrived without this column because nothing could approve a
| report yet, and a privacy rule stated as "private until its parent record is
| approved" cannot be enforced while no row has a parent. Moderation exists now
| (HW-E14), so the parent does too, and with it the rule.
|
| WHY A COLUMN AND NOT A PIVOT. A photograph is taken for one report and makes
| no sense without it; there is no case where the same file belongs to two.
| A pivot would also make "this photograph is unattached" — the state every
| upload is in for the minute between the upload and the submission — a row
| that does not exist rather than a NULL, and the cleanup of abandoned uploads
| reads exactly that state.
|
| ON DELETE CASCADE, because a deleted report must not leave its photographs
| behind. The objects themselves are deleted by the application, which knows
| about both disks; the cascade is what stops a row outliving its report if
| anything ever deletes one straight from SQL.
|
| THE CHECK IS THE REQUIREMENT. `media_public_is_published` says a row may only
| be marked public if it is processed AND attached to something — so the one
| state FR-MED-03 forbids, a visible photograph with no approved parent behind
| it, cannot be written at all. The approval path is what sets visibility, and
| this is what stops any other path from getting it wrong.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->uuid('issue_id')->nullable()->after('id');

            /*
             * The order the reporter chose. A citizen photographing a blocked
             * drain takes the wide shot first for a reason, and a gallery that
             * reordered itself by upload completion would lose that.
             */
            $table->unsignedSmallInteger('position')->default(0)->after('issue_id');

            $table->foreign('issue_id')->references('id')->on('issues')->cascadeOnDelete();
            $table->index(['issue_id', 'position']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE media
                ADD CONSTRAINT media_public_is_published
                    CHECK (
                        visibility <> 'public'
                        OR (status = 'ready' AND issue_id IS NOT NULL)
                    )
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE media DROP CONSTRAINT IF EXISTS media_public_is_published');

        Schema::table('media', function (Blueprint $table): void {
            $table->dropForeign(['issue_id']);
            $table->dropIndex(['issue_id', 'position']);
            $table->dropColumn(['issue_id', 'position']);
        });
    }
};
