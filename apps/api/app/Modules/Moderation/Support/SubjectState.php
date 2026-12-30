<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Support;

use App\Modules\Corrections\Models\Correction;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\ContentFlag;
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
 * Promise evidence is named in the enum and in the column's CHECK because the
 * queue has to be able to hold it, but it does not exist yet; the loud
 * failure is deliberate,
 * so that whoever adds one is told here rather than finding that decisions on
 * their new subject silently changed nothing. That failure caught the
 * corrections endpoint queueing an item this class could not settle
 * (`HW-E15-F01-T01` shipped before `HW-E15-F02-T01`), which is what it is
 * for.
 */
final class SubjectState
{
    public function __construct(private readonly PublishIssueMedia $media) {}

    /**
     * @param  string|null  $note  The deciding moderator's own words, where
     *                             the subject has somewhere to keep them.
     */
    public function apply(ModerationItem $item, ModerationState $state, ?string $note = null): void
    {
        match ($item->subject_type) {
            ModerationSubject::Issue => $this->applyToIssue($item, $state),
            ModerationSubject::Correction => $this->applyToCorrection($item, $state, $note),
            ModerationSubject::ContentFlag => $this->applyToFlags($item, $state),
            ModerationSubject::PromiseEvidence => throw new RuntimeException(
                "Moderation of {$item->subject_type->value} is not implemented: "
                .'add it to SubjectState before queueing one.',
            ),
        };
    }

    /**
     * A correction has no public page and no status timeline: once it is
     * settled, the row is the only record of what was decided about it. So
     * `resolution_note` keeps the moderator's words, and the state says what
     * was done.
     *
     * The note IS copied here, where the audit event deliberately does not
     * copy it. The objection there is that `audit_events` is append-only and
     * a note in it would outlive the deletion of the report it was about
     * (NFR-PRV-03). `corrections` is an ordinary table: deleting the
     * correction takes the note with it, which is the behaviour that
     * objection was asking for.
     */
    private function applyToCorrection(ModerationItem $item, ModerationState $state, ?string $note): void
    {
        $correction = Correction::query()->findOrFail($item->subject_id);

        $correction->state = $state;

        /*
         * An empty note does not erase one left by an earlier decision. A
         * correction can be flagged, reviewed and then approved, and the
         * reason it was flagged is worth more than the blank that settled it.
         */
        if ($note !== null && trim($note) !== '') {
            $correction->resolution_note = trim($note);
        }

        $correction->save();
    }

    /**
     * Every flag that is part of this item, since one ruling answers all of
     * them (FR-ISS-13). What an upheld flag does to the REPORT is not here:
     * that is a decision about another item, with its own row in the log, and
     * TakeDownFlaggedReport writes it.
     */
    private function applyToFlags(ModerationItem $item, ModerationState $state): void
    {
        ContentFlag::query()->where('moderation_item_id', $item->id)->update(['state' => $state]);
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
