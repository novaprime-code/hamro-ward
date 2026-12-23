<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Resources;

use App\Modules\Issues\Models\Issue;
use App\Modules\Media\Http\Resources\PhotographResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An approved report as the public sees it (FR-ISS-05, FR-ISS-06, FR-ISS-09).
 *
 * The shape is an allowlist, field by field. Nothing here reads
 * `$this->resource->toArray()` or spreads the row, because the row has
 * columns — the account that reported it, the relationship snapshot, the
 * client fingerprint, the exact point — that must never appear in public, and
 * a shape built by subtraction becomes wrong the moment somebody adds a
 * column (docs/12 §12.3: "Identity in public: never shown").
 *
 * There is no `reporter` key of any kind, not even an anonymised one. A page
 * showing "Community report" needs no identifier, and an opaque per-reporter
 * token in a public feed is a correlation key for everything that person has
 * ever reported.
 *
 * @property Issue $resource
 */
final class PublicIssueResource extends JsonResource
{
    public static $wrap = null;

    /**
     * What was said about this problem and when (FR-ISS-08).
     *
     * On a detail page only: it is the record a citizen follows their report
     * by, and a list of twenty reports does not need twenty of them.
     *
     * Notes come in both languages when both exist. The actor is NOT named:
     * who moderated a report is staff information, and "the municipality
     * acknowledged this" is the public fact.
     *
     * @return list<array<string, mixed>>
     */
    public static function timeline(Issue $issue): array
    {
        return $issue->statusEvents->map(fn ($event): array => [
            'from_status' => $event->from_status?->value,
            'to_status' => $event->to_status->value,
            'note' => ['ne' => $event->note_ne, 'en' => $event->note_en],
            'at' => $event->created_at->toIso8601String(),
        ])->values()->all();
    }

    /**
     * The photographs a reader may see (FR-MED-03).
     *
     * Only the published ones, and the filter is PhotographResource's rather
     * than a condition written out here: a report can hold a photograph that
     * is still processing, one that failed, and — for the moments between a
     * decision and its copies landing — one whose state has moved but whose
     * objects have not. Every one of those returns null and drops out.
     *
     * An approved report with no publishable photograph gets an empty list,
     * not a missing key. A client branching on "is this field here" would
     * draw a gallery for a report that has none.
     *
     * @return list<array<string, mixed>>
     */
    public static function photographs(Issue $issue): array
    {
        $published = [];

        foreach ($issue->photos as $photo) {
            $one = PhotographResource::published($photo);

            if ($one !== null) {
                $published[] = $one;
            }
        }

        return $published;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $issue = $this->resource;
        $category = $issue->category;

        return [
            'public_id' => $issue->public_id,
            'category' => [
                'key' => $issue->category_key,
                'label' => ['ne' => $category?->label_ne, 'en' => $category?->label_en],
                'icon' => $category?->icon,
            ],
            'title' => $issue->title,
            'description' => $issue->description,
            'language' => $issue->language->value,
            'lifecycle_status' => $issue->lifecycle_status->value,
            'confirmations_count' => $issue->confirmations_count,

            /*
             * The provenance label the ward page prints beside every report
             * (docs/09 §5.5). It is a constant rather than something the
             * client decides: a report's authority is that a member of the
             * public sent it and a moderator let it through, and that is not
             * the same kind of claim as a sourced seat.
             */
            'provenance' => 'community_report',

            'location' => $this->location(),

            /*
             * Only loaded where a caller asked for them. A ward page lists
             * twenty reports and shows no pictures, so it does not pay for
             * twenty media queries; the detail page eager-loads `photos` and
             * gets them.
             */
            'photographs' => $issue->relationLoaded('photos') ? self::photographs($issue) : [],

            // The day it was reported and the day it was published. Both, in
            // full: how long a report waited for review is a fact about the
            // platform's own conduct, and not one to round away.
            'submitted_at' => $issue->submitted_at->toIso8601String(),
            'published_at' => $issue->published_at?->toIso8601String(),
        ];
    }

    /**
     * The location, at the precision the reporter chose (FR-ISS-09).
     *
     * `precision` is always present so a client can label what it is drawing:
     * a pin at a rounded point with no indication that it is rounded invites
     * a reader to go and look at the wrong house.
     *
     * @return array<string, mixed>
     */
    private function location(): array
    {
        $issue = $this->resource;

        /*
         * Rounded in SQL by ApprovedIssues, and null for `ward_only`. Cast
         * from numeric: PostgreSQL's round() returns a decimal, which arrives
         * as a string over PDO, and a JSON coordinate that is sometimes
         * "27.712" and sometimes 27.712 breaks a map client in a way that is
         * tedious to find.
         */
        $latitude = $issue->getAttribute('latitude');
        $longitude = $issue->getAttribute('longitude');

        return [
            'precision' => $issue->location_public_precision->value,
            'latitude' => $latitude === null ? null : (float) $latitude,
            'longitude' => $longitude === null ? null : (float) $longitude,
            'text' => $issue->location_text,
        ];
    }
}
