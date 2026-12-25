<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Per-ward report velocity alerts (HW-E14-F05-T01; FR-MOD-06, docs/12 §16)
|--------------------------------------------------------------------------
|
| docs/12 §16 answers mass political brigading with "per-ward report velocity
| alert to moderators". Until now nothing watched report velocity, so a
| coordinated run of reports against one ward arrived in the queue as ordinary
| volume and the first person to notice was whoever was on the rota — the v0.2
| security review's one finding that left a documented control unbuilt
| (`15` `F-05`, medium).
|
| A row here is a statement about a window of time, not about a report. It
| names no reporter and no report: a moderator is being told "ward 4 took
| eleven reports from nine different senders in six hours, against a baseline
| of about one" — which is the fact that matters — and the reports themselves
| are already in the queue to be read on their own merits. Keeping identities
| out of this table means the alert can be kept long after the reports' own
| reporter links are let go (docs/12 §15).
|
| Not an append-only table. An alert is answered — acknowledged or dismissed,
| with a note — and that answer belongs on the row a moderator is looking at.
| The audit trail of who answered it is in `audit_events`, which IS append-only
| and is where that question is asked.
*/

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_velocity_alerts', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->uuid('ward_id');

            /*
             * The window the alert is about, stored rather than derived: the
             * configured window length can change with a deploy, and an alert
             * raised last month must keep saying what it actually measured.
             */
            $table->timestampTz('window_started_at');
            $table->timestampTz('window_ended_at');

            $table->integer('reports');

            /*
             * Distinct senders in the window, which is the number that tells
             * brigading from a burst. Twenty reports from one person is the
             * rate limiter's problem and it already has it; twenty reports
             * from twenty people against one ward is the thing §16 is about.
             */
            $table->integer('distinct_reporters');

            /*
             * This ward's own normal rate, and how many times over it the
             * window ran. A ward of 400 households and one of 9,000 do not
             * share a threshold, so the number that triggered the alert is
             * relative and is kept so a moderator can see what "unusual"
             * meant here.
             */
            $table->decimal('baseline_per_hour', 8, 3);
            $table->decimal('multiple', 8, 2);

            $table->string('state', 20)->default('open');

            $table->uuid('answered_by')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->text('note')->nullable();

            $table->timestampsTz();

            $table->foreign('ward_id')->references('id')->on('admin_units')->cascadeOnDelete();

            $table->index(['state', 'created_at']);
            $table->index(['ward_id', 'created_at']);
        });

        DB::statement("
            ALTER TABLE report_velocity_alerts
            ADD CONSTRAINT report_velocity_alerts_state_check
            CHECK (state IN ('open', 'acknowledged', 'dismissed'))
        ");

        // An answered alert says who answered it and when; an open one says
        // neither. Half an answer is a row nobody can read.
        DB::statement("
            ALTER TABLE report_velocity_alerts
            ADD CONSTRAINT report_velocity_alerts_answer_is_whole
            CHECK (
                (state = 'open' AND answered_by IS NULL AND answered_at IS NULL)
                OR (state <> 'open' AND answered_by IS NOT NULL AND answered_at IS NOT NULL)
            )
        ");

        DB::statement('
            ALTER TABLE report_velocity_alerts
            ADD CONSTRAINT report_velocity_alerts_window_is_ordered
            CHECK (window_ended_at > window_started_at)
        ');

        DB::statement('
            ALTER TABLE report_velocity_alerts
            ADD CONSTRAINT report_velocity_alerts_counts_are_sane
            CHECK (reports > 0 AND distinct_reporters > 0 AND distinct_reporters <= reports)
        ');

        /*
         * The detector asks one question per ward — how many reports arrived
         * between two times — and `issues` had no index that answers it. The
         * existing (ward_id, moderation_state, lifecycle_status) index is for
         * reading a ward's published reports, and would make this a scan of
         * every report the ward has ever had.
         */
        Schema::table('issues', function (Blueprint $table): void {
            $table->index(['ward_id', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropIndex(['ward_id', 'submitted_at']);
        });

        Schema::dropIfExists('report_velocity_alerts');
    }
};
