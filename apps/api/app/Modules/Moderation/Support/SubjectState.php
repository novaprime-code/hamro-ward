<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Support;

use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Actions\PublishIssueMedia;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationItem;
use RuntimeException;

/**
 * Writes a decision through to the thing it was about.
 *
 * `moderation_items.state` mirrors the subject; the subject's own column is
 * the truth, because that is what every read path already asks — a ward page
 * lists `issues` where `moderation_state = 'approved'` and knows nothing
 * about queues. So a decision has to land in both, in one transaction, and
 * this is the half that knows how to reach the subject.
 *
 * Only `issue` is implemented. The other three subject types are named in the
 * enum and in the column's CHECK because the queue has to be able to hold
 * them, but corrections, flags and promise evidence do not exist yet; the
 * loud failure is deliberate, so that whoever adds one is told here rather
 * than finding that decisions on their new subject silently changed nothing.
 */
final class SubjectState
{
    public function __construct(private readonly PublishIssueMedia $media) {}

    public function apply(ModerationItem $item, ModerationState $state): void
    {
        match ($item->subject_type) {
            ModerationSubject::Issue => $this->applyToIssue($item, $state),
            ModerationSubject::Correction,
            ModerationSubject::ContentFlag,
            ModerationSubject::PromiseEvidence => throw new RuntimeException(
                "Moderation of {$item->subject_type->value} is not implemented: "
                .'add it to SubjectState before queueing one.',
            ),
        };
    }

    private function applyToIssue(ModerationItem $item, ModerationState $state): void
    {
        $issue = Issue::query()->findOrFail($item->subject_id);

        $issue->moderation_state = $state;

        /*
         * published_at is set once, the first time the public can see it, and
         * never moved afterwards. It is the date a reader sees on the report,
         * so a report that was approved, flagged and approved again must not
         * appear to have been reported this afternoon.
         */
        if ($state === ModerationState::Approved && $issue->published_at === null) {
            $issue->published_at = now();
        }

        $issue->save();

        /*
         * The photographs follow the report across the same line, in the same
         * breath (FR-MED-03). Not a listener on the save and not a queued
         * job: a report whose text is public while its photographs are not —
         * or worse, the other way round — is a privacy outcome, and the gap
         * where it is true should not be a queue's length. It is outside the
         * transaction's reach in any case, because the copies are objects in
         * a bucket and no database can roll those back; doing it here, right
         * after the row that authorises it, is as close as the two can get.
         */
        if ($state === ModerationState::Approved) {
            $this->media->publish($issue->id);

            return;
        }

        $this->media->withdraw($issue->id);
    }
}
