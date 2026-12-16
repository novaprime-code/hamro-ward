<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Accounts\Models\UserIssueIndexEntry;
use App\Modules\Geography\Support\LocalLevelPath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in citizen's own reports, as their list shows it
 * (HW-E30-F03-T01, docs/12 §14).
 *
 * Built from central's index, not from the municipality's row: that is the
 * whole point of the index — a list spanning several municipalities without
 * opening any of them (docs/12 §4.4).
 *
 * It says more than the public resource does, and deliberately: this is the
 * one place a person is told the moderation state of their own report, which
 * no public response ever carries. It still says nothing about WHO reported
 * it — the reader already knows, and the row is only ever served to them.
 *
 * `published` rather than a bare state for the screen to interpret: whether
 * there is a public page to link to is a question about the platform, and
 * answering it here keeps one definition of "approved means visible".
 *
 * @property UserIssueIndexEntry $resource
 */
final class MyIssueResource extends JsonResource
{
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $ward = $entry->ward;
        $localLevel = $ward?->parent;

        return [
            'public_id' => $entry->public_id,
            'title' => $entry->title,
            'language' => $entry->language->value,
            'moderation_state' => $entry->moderation_state->value,
            'lifecycle_status' => $entry->lifecycle_status->value,
            'published' => $entry->moderation_state->isPubliclyVisible(),
            'ward' => [
                'number' => $ward?->ward_number,
                'slug_path' => $localLevel === null ? null : LocalLevelPath::of($localLevel),
            ],
            'local_level' => [
                'name' => ['ne' => $localLevel?->name_ne, 'en' => $localLevel?->name_en],
                'type' => $localLevel?->local_level_type?->value,
            ],
            'submitted_at' => $entry->submitted_at->toIso8601String(),
            'updated_at' => $entry->updated_at->toIso8601String(),
        ];
    }
}
