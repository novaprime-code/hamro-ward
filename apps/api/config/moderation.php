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

];
