<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Http\Resources\PublicIssueResource;
use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Http\Resources\PhotographResource;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Models\IssueAppeal;
use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;

/**
 * One of the citizen's own reports in full, read from the municipality that
 * holds it (HW-E30-F03-T01, docs/12 §14).
 *
 * This is the only response in the API that shows a person the text of a
 * report the public cannot see. It is reached only after the owning
 * municipality has confirmed `reporter_user_id` matches the session — see
 * MyIssuesController — never from central's index, which is a cache and must
 * decide nothing.
 *
 * It is NOT a JsonResource. A resource is a row's public shape, and this is
 * three rows from three tables answering one screen's question: what did I
 * report, where did it get to, and if it was refused, why.
 */
final class MyIssueDetailResource
{
    /**
     * @param  array<string, mixed>  $ward
     * @param  array<string, mixed>  $localLevel
     * @return array<string, mixed>
     */
    public static function from(Issue $issue, array $ward, array $localLevel): array
    {
        $category = $issue->category;
        $appeal = IssueAppeal::query()->where('issue_id', $issue->id)->first();

        return [
            'public_id' => $issue->public_id,
            'title' => $issue->title,
            'description' => $issue->description,
            'language' => $issue->language->value,
            'category' => [
                'key' => $issue->category_key,
                'label' => ['ne' => $category?->label_ne, 'en' => $category?->label_en],
                'icon' => $category?->icon,
            ],
            'moderation_state' => $issue->moderation_state->value,
            'lifecycle_status' => $issue->lifecycle_status->value,
            'published' => $issue->moderation_state->isPubliclyVisible(),

            /*
             * The reporter's own words about where, verbatim, and no
             * coordinates at all. They chose a precision for what the PUBLIC
             * sees (FR-ISS-09); their own screen has no use for a point, and
             * sending one back would put the exact location into a response
             * again for no reader who needs it.
             */
            'location_text' => $issue->location_text,

            /*
             * Their own photographs, whatever state they are in
             * (HW-E12-F01-T03). No URLs: these are fetched one at a time from
             * the route under this report's own address, which re-checks on
             * every request that the session is the reporter's.
             *
             * A reporter is shown a photograph that failed to process, and
             * told so, rather than left wondering which of the three they
             * sent did not arrive.
             */
            'photographs' => $issue->photos
                ->map(fn ($photo): array => PhotographResource::inReview($photo))
                ->values()
                ->all(),

            'ward' => $ward,
            'local_level' => $localLevel,

            'submitted_at' => $issue->submitted_at->toIso8601String(),
            'published_at' => $issue->published_at?->toIso8601String(),

            /*
             * The public timeline, which the reporter may of course read: it
             * is the record their tracking code exists to follow. Empty until
             * a moderator approves the report, because nothing public has
             * happened to it yet.
             */
            'timeline' => PublicIssueResource::timeline($issue),

            'refusal' => self::refusal($issue),

            /*
             * The appeal (FR-ISS-15). What became of it needs no field of its
             * own: the report's state is the answer.
             */
            'can_appeal' => $appeal === null && $issue->moderation_state === ModerationState::Rejected,
            'appeal' => $appeal === null ? null : [
                'message' => $appeal->message,
                'submitted_at' => $appeal->created_at->toIso8601String(),
            ],
        ];
    }

    /**
     * Why a refused report was refused — the reason code, and nothing else
     * (docs/12 §14).
     *
     * The code, not the moderator's note: the note is a moderator's working
     * words to other moderators, written in the queue where nobody expects a
     * citizen to be reading, and the one thing a person is owed is the
     * category of the refusal in plain language. The web tier translates the
     * code; sending English prose from here would make the Nepali site
     * explain itself in English.
     *
     * `reason` can be null even for a rejected report: the earliest rejections
     * were recorded before a reason code was required, and a screen that said
     * nothing at all would be worse than one that says it was refused and
     * offers the appeal.
     *
     * @return array<string, mixed>|null
     */
    private static function refusal(Issue $issue): ?array
    {
        if ($issue->moderation_state->isPubliclyVisible()) {
            return null;
        }

        if ($issue->moderation_state->value === 'pending') {
            return null;
        }

        $item = ModerationItem::query()
            ->where('subject_type', 'issue')
            ->where('subject_id', $issue->id)
            ->first();

        if (! $item instanceof ModerationItem) {
            return ['state' => $issue->moderation_state->value, 'reason' => null, 'at' => null];
        }

        /*
         * The decision that CARRIES the reason, which is the reject or
         * archive itself — not whatever settled the item.
         *
         * Under the two-person rule (D-002) a rejection is two rows: a
         * `reject` that proposes and records the reason, and a `Confirm` that
         * settles and records no reason of its own. Selecting the settling row
         * would therefore find nothing to say. Taking the LATEST reject or
         * archive is what makes a declined proposal harmless: the item went
         * back to open, and whichever proposal led to the state the report is
         * actually in was written after it.
         */
        $decision = ModerationDecision::query()
            ->where('moderation_item_id', $item->id)
            ->whereIn('decision', [
                ModerationDecisionType::Reject->value,
                ModerationDecisionType::Archive->value,
            ])
            ->orderByDesc('created_at')
            ->first();

        return [
            'state' => $issue->moderation_state->value,
            'reason' => $decision?->reason_code?->value,

            /*
             * When the reason was written, which under the two-person rule is
             * the proposal rather than the confirmation that followed it. The
             * gap is minutes, and this field is about the reason, not about
             * the mechanics of who agreed with whom.
             */
            'at' => $decision?->created_at?->toIso8601String(),
        ];
    }
}
