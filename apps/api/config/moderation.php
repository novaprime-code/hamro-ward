<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Moderation (FR-MOD-01..06, docs/05 §8)
|--------------------------------------------------------------------------
|
| What the queue promises and how long it has to keep the promise. These need
| a deploy to change, like the reporting limits and for the same reason: a
| turnaround target that can be moved from a screen gets moved when the queue
| is behind, which is exactly when the number should stay still and be
| missed visibly.
*/

return [

    /*
    | Target turnaround per queue, in hours (FR-MOD-05: the queue shows time
    | since submission against the target).
    |
    | `issues` is 24 to match the receipt a citizen is given at submission
    | (config/issues.php `review_hours`, docs/09 §5.5). The two numbers are
    | the same promise read from different ends, and if they ever disagree the
    | citizen's copy is the one that is wrong.
    */
    'turnaround_hours' => [
        'issues' => (int) env('MODERATION_TURNAROUND_ISSUES', 24),
        'corrections' => (int) env('MODERATION_TURNAROUND_CORRECTIONS', 72),
        'flags' => (int) env('MODERATION_TURNAROUND_FLAGS', 24),
        'evidence' => (int) env('MODERATION_TURNAROUND_EVIDENCE', 72),
    ],

    /*
    | Per-ward report velocity (HW-E14-F05-T01; FR-MOD-06, docs/12 §16).
    |
    | The brigading alert. Every number here is deliberately a judgement
    | rather than a discovery: nobody has watched a real Nepali ward's report
    | rate yet, so these are starting points to be moved once a pilot has a
    | month of traffic, and they are in config rather than in code so that
    | moving them is a deploy and not an edit.
    |
    | The shape of the question: did this ward take more reports in the last
    | `window_hours` than `multiple` times its own average over the preceding
    | `baseline_days`, from at least `distinct_reporters` different senders,
    | and at least `floor` of them in total.
    */
    'velocity' => [
        /*
        | Six hours, not one. An hour is short enough that an ordinary evening
        | in a ward with a burst water main looks like a campaign; a day is
        | long enough that a campaign is finished before anybody is told.
        */
        'window_hours' => (int) env('MODERATION_VELOCITY_WINDOW_HOURS', 6),

        /*
        | Fourteen days of baseline, which is two of every weekday. A week
        | would let one bad Saturday set the normal for the next Saturday.
        */
        'baseline_days' => (int) env('MODERATION_VELOCITY_BASELINE_DAYS', 14),

        'multiple' => (float) env('MODERATION_VELOCITY_MULTIPLE', 5.0),

        /*
        | Below these two, no alert however large the multiple. A ward whose
        | baseline is a report a fortnight is at fifty times its average on
        | its second report of the day, and waking the rota for that is how
        | the rota learns to ignore the alert.
        |
        | `distinct_reporters` is the one that distinguishes brigading from a
        | burst: one person filing repeatedly is the rate limiter's business
        | and it already has it (config/issues.php).
        */
        'floor' => (int) env('MODERATION_VELOCITY_FLOOR', 6),
        'distinct_reporters' => (int) env('MODERATION_VELOCITY_DISTINCT_REPORTERS', 4),

        /*
        | How long after an alert before the same ward can raise another, so
        | that a campaign lasting a day is one alert a moderator answers
        | rather than four identical ones they stop reading. An open alert
        | suppresses new ones for the same ward in any case.
        */
        'cooldown_hours' => (int) env('MODERATION_VELOCITY_COOLDOWN_HOURS', 24),
    ],

];
