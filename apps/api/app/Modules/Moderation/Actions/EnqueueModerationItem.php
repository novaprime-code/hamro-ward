<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Actions;

use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationItem;
use Illuminate\Support\Carbon;

/**
 * Puts something into the queue (FR-MOD-01, FR-MOD-05, HW-E14-F01-T01).
 *
 * Called inside the writing action's own transaction — SubmitIssue's, today —
 * so that a report and its queue item either both exist or neither does. A
 * report with no item would be invisible to every moderator while looking
 * perfectly fine in the database, which is the worst shape this failure could
 * take: nobody notices until a citizen asks why nothing happened.
 *
 * Idempotent on (subject_type, subject_id), which the unique index also
 * enforces: a retried submission, or a backfill run twice, must not produce
 * two items to decide separately.
 */
final class EnqueueModerationItem
{
    public function handle(
        ModerationSubject $subject,
        string $subjectId,
        ?string $wardId = null,
        int $priority = 0,
        bool $isRestricted = false,
    ): ModerationItem {
        $queue = $subject->queue();

        return ModerationItem::query()->firstOrCreate(
            [
                'subject_type' => $subject,
                'subject_id' => $subjectId,
            ],
            [
                'queue' => $queue,
                'state' => ModerationState::Pending,
                'is_restricted' => $isRestricted,
                'ward_id' => $wardId,
                'priority' => $priority,
                'due_at' => $this->dueAt($queue->value),
            ],
        );
    }

    /**
     * The target turnaround, counted from now rather than stored as a
     * duration, so that moving the target does not silently re-promise
     * everything already in the queue (FR-MOD-05).
     */
    private function dueAt(string $queue): Carbon
    {
        /** @var array<string, int> $hours */
        $hours = (array) config('moderation.turnaround_hours', []);

        return now()->addHours($hours[$queue] ?? 24);
    }
}
