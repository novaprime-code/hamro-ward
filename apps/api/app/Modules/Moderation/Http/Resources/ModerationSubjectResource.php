<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Resources;

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Http\Resources\PhotographResource;
use App\Modules\Moderation\Enums\ModerationSubject as Subject;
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
    /**
     * @return array<string, mixed>|null
     */
    public static function for(ModerationItem $item): ?array
    {
        return match ($item->subject_type) {
            Subject::Issue => self::issue($item),
            // Named in the enum so the queue can hold them; nothing creates
            // one yet (HW-E15-F01-T01 and onwards).
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function issue(ModerationItem $item): ?array
    {
        $issue = Issue::query()->with(['category', 'photos'])->find($item->subject_id);

        if ($issue === null) {
            return null;
        }

        $ward = $item->ward_id === null ? null : TenantAdminUnit::query()->find($item->ward_id);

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
            'submitted_at' => $issue->submitted_at->toIso8601String(),
            'published_at' => $issue->published_at?->toIso8601String(),
        ];
    }
}
