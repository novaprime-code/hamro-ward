<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Resources;

use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Models\CorrectionNote;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Models\ContentFlag;
use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Http\Resources\PhotographResource;
use App\Modules\Moderation\Enums\ModerationSubject as Subject;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationItem;

/**
 * What an item is actually about, as a moderator needs to see it
 * (`HW-E14-F01-T03`).
 *
 * A separate class from the item because the item is the work and this is the
 * content, and because the content differs per subject type while the work
 * does not.
 *
 * **It carries no reporter.** Not the account, not the relationship snapshot,
 * not the fingerprint, and not an opaque token standing for any of them. A
 * moderator judges whether a report may be published, and the requirement for
 * that is the text, the category and the place — knowing who sent it can only
 * change the decision in ways the project does not want (docs/12 §12.3:
 * "Identity to moderators: not shown by default"). The abuse case has its own
 * answer, which is the rate limits, and those run without a moderator seeing
 * anything.
 *
 * The exact coordinate is not here either. A moderator deciding a drainage
 * report does not need the reporter's doorstep; `precision` and the ward are
 * what the decision turns on.
 */
final class ModerationSubjectResource
{
    /** Enough to judge by. A campaign's hundredth flag says what its tenth did. */
    private const FLAGS_SHOWN = 50;

    /**
     * @return array<string, mixed>|null
     */
    public static function for(ModerationItem $item): ?array
    {
        return match ($item->subject_type) {
            Subject::Issue => self::issue($item->subject_id),
            Subject::Correction => self::correction($item),
            Subject::ContentFlag => self::flags($item),
            // Named in the enum so the queue can hold it; nothing creates a
            // piece of promise evidence yet.
            default => null,
        };
    }

    /**
     * A correction, as a moderator needs to read it (`HW-E15-F02-T01`).
     *
     * **The contact is not here**, and that is the whole of the thought. A
     * signed-out reader may leave an address so somebody can ask them what
     * they meant; reading the queue is open to every role in a municipality
     * (ModerationQueueController), so putting it in this body would hand that
     * address to the widest audience in the system to answer a question
     * nothing is yet built to ask. It stays encrypted in the row until
     * there is a reply path, which is `HW-E15-F02-T02`. Nor is the
     * submitter's account or fingerprint here, for the reason the class
     * comment above gives.
     *
     * `page_url` is the reader's own words about what is wrong, in effect:
     * where they were standing when they noticed. `subject` is what the
     * server made of it — the record the correction is about, when the page
     * named one — and the two are shown separately because a page that
     * resolved to no record is a correction a moderator has to read more
     * carefully, not less.
     *
     * @return array<string, mixed>|null
     */
    private static function correction(ModerationItem $item): ?array
    {
        $correction = Correction::query()->find($item->subject_id);

        if ($correction === null) {
            return null;
        }

        $ward = $item->ward_id === null ? null : TenantAdminUnit::query()->find($item->ward_id);
        $note = CorrectionNote::query()->where('correction_id', $correction->id)->first();

        return [
            'type' => 'correction',
            'public_id' => $correction->public_id,
            'page_url' => $correction->page_url,
            'message' => $correction->message,
            'suggested_source_url' => $correction->suggested_source_url,
            'subject' => $correction->subject_type === null ? null : [
                'type' => $correction->subject_type,
                'id' => $correction->subject_id,
            ],
            'ward' => $ward === null ? null : [
                'number' => $ward->ward_number,
                'name' => ['ne' => $ward->name_ne, 'en' => $ward->name_en],
            ],
            /*
             * Whether a contact was left, without the contact. A moderator
             * deciding whether to reject something unclear is better off
             * knowing that somebody could be asked than guessing, and the
             * boolean gives up nothing about them.
             */
            'has_contact' => $correction->reporter_contact !== null,
            'from_account' => $correction->reporter_user_id !== null,
            'moderation_state' => $correction->state->value,
            'resolution_note' => $correction->resolution_note,

            // When the sender was told, if they could be (HW-E15-F02-T02).
            'reply_sent_at' => $correction->reply_sent_at?->toIso8601String(),

            // The public "corrected on" line (FR-COR-03), and whether there
            // is a page it could go on at all.
            'can_carry_note' => $correction->canCarryANote(),
            'public_note' => $note === null ? null : [
                'summary_ne' => $note->summary_ne,
                'summary_en' => $note->summary_en,
                'written_at' => $note->created_at->toIso8601String(),
            ],
            'submitted_at' => $correction->created_at->toIso8601String(),
        ];
    }

    /**
     * What readers objected to, and the report they objected to, together: a
     * moderator cannot judge either without the other (`HW-E11-F03-T02`).
     * Nobody who flagged is named, and nor is how many clients one of them
     * may be.
     *
     * @return array<string, mixed>|null
     */
    private static function flags(ModerationItem $item): ?array
    {
        $flags = ContentFlag::query()
            ->where('moderation_item_id', $item->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $total = $flags->count();
        $shown = $flags->limit(self::FLAGS_SHOWN)->get();
        $first = $shown->first();

        if ($first === null) {
            return null;
        }

        return [
            'type' => 'content_flag',
            'total' => $total,
            'flags' => $shown
                ->map(fn (ContentFlag $flag): array => [
                    'id' => $flag->id,
                    'reason' => $flag->reason->value,
                    'details' => $flag->details,
                    'submitted_at' => $flag->created_at->toIso8601String(),
                ])
                ->all(),
            'report' => self::issue($first->subject_id),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function issue(string $issueId): ?array
    {
        $issue = Issue::query()->with(['category', 'photos'])->find($issueId);

        if ($issue === null) {
            return null;
        }

        $ward = TenantAdminUnit::query()->find($issue->ward_id);
        $appeal = IssueAppeal::query()->where('issue_id', $issue->id)->first();

        return [
            'type' => 'issue',
            'public_id' => $issue->public_id,
            'title' => $issue->title,
            'description' => $issue->description,
            'language' => $issue->language->value,
            'category' => [
                'key' => $issue->category_key,
                'label' => [
                    'ne' => $issue->category?->label_ne,
                    'en' => $issue->category?->label_en,
                ],
            ],
            'ward' => $ward === null ? null : [
                'number' => $ward->ward_number,
                'name' => ['ne' => $ward->name_ne, 'en' => $ward->name_en],
            ],
            'location' => [
                'precision' => $issue->location_public_precision->value,
                'text' => $issue->location_text,
            ],
            /*
             * The photographs, with no URLs (HW-E12-F01-T03). A moderator
             * sees them through the staff media route, which checks their
             * membership on every request; a link in this body would be one
             * that kept working after they lost it.
             *
             * Every photograph, including the ones still processing and the
             * ones that failed. A moderator deciding a report should be told
             * that a picture is coming, or that one could not be read, rather
             * than deciding from a gallery that quietly has fewer items in it
             * than the citizen sent.
             */
            'photographs' => $issue->photos
                ->map(fn ($photo): array => PhotographResource::inReview($photo))
                ->values()
                ->all(),

            'moderation_state' => $issue->moderation_state->value,
            'lifecycle_status' => $issue->lifecycle_status->value,
            // How many neighbours said "I see this too": what somebody
            // moving the report to `community_confirmed` is going on.
            'confirmations_count' => $issue->confirmations_count,

            // The reporter's own case for looking again (FR-ISS-15).
            'appeal' => $appeal === null ? null : [
                'message' => $appeal->message,
                'submitted_at' => $appeal->created_at->toIso8601String(),
            ],

            'submitted_at' => $issue->submitted_at->toIso8601String(),
            'published_at' => $issue->published_at?->toIso8601String(),
        ];
    }
}
