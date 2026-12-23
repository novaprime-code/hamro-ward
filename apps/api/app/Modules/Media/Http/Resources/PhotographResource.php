<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Resources;

use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Enums\MediaVisibility;
use App\Modules\Media\Models\Media;
use Illuminate\Support\Facades\Storage;

/**
 * A photograph, in the two shapes the platform has for one
 * (HW-E12-F01-T03; FR-MED-03).
 *
 * The difference between them is not formatting, it is reach:
 *
 *  - `published` describes a photograph anyone may look at, and carries real
 *    URLs on the public disk. It returns null for anything not public, so a
 *    caller that forgot to filter still cannot leak one.
 *  - `inReview` describes a photograph only a moderator or its own reporter
 *    may look at, and carries no URL at all. The bytes come from a route that
 *    checks who is asking, every time, because the private disk is a bucket
 *    with no public address in a deployment and must stay one.
 *
 * Both say the size, so a page can reserve the space before the image loads
 * rather than reflowing a report as each one arrives — on a 3G connection
 * that reflow is most of the time the reader spends on the page.
 */
final class PhotographResource
{
    /**
     * One published photograph, or null if this one is not published.
     *
     * The visibility column is the gate rather than the parent's state: it is
     * the thing PublishIssueMedia maintains alongside the objects themselves,
     * so a row that says public is a row whose bytes are in the public
     * bucket. Asking the parent instead would be asking a second source
     * whether the first is right.
     *
     * @return array<string, mixed>|null
     */
    public static function published(Media $media): ?array
    {
        if ($media->visibility !== MediaVisibility::Public || $media->status !== MediaStatus::Ready) {
            return null;
        }

        $disk = Storage::disk((string) config('media.public_disk'));
        $variants = [];

        foreach ($media->variants as $name => $variant) {
            if (! isset($variant['key']) || ! is_string($variant['key'])) {
                continue;
            }

            $variants[(string) $name] = [
                'url' => $disk->url($variant['key']),
                'width' => (int) ($variant['width'] ?? 0),
                'height' => (int) ($variant['height'] ?? 0),
            ];
        }

        if ($variants === []) {
            return null;
        }

        return ['id' => $media->id, 'variants' => $variants];
    }

    /**
     * One photograph as the people entitled to see it before publication do.
     *
     * `status` is here and not in the published shape because it is the whole
     * point of this one: a moderator looking at a report needs to know the
     * difference between "no photograph" and "a photograph that is still
     * being processed", and a reporter needs to be told when one of theirs
     * could not be read rather than left with a blank space.
     *
     * @return array<string, mixed>
     */
    public static function inReview(Media $media): array
    {
        return [
            'id' => $media->id,
            'status' => $media->status->value,
            'width' => $media->width,
            'height' => $media->height,
            'variants' => array_keys($media->variants),
            'error' => $media->error,
        ];
    }
}
