<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Enums\MediaVisibility;
use App\Modules\Media\Models\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Moves a report's photographs across the privacy line, in either direction
 * (HW-E12-F01-T03; FR-MED-03).
 *
 * "Private until its parent record is approved" is a sentence about storage,
 * not about a flag. Two buckets, and a photograph is in the reachable one
 * only while a moderator's approval stands:
 *
 *   publish   copy each variant to the public disk, then mark it public
 *   withdraw  mark it private, then delete the public copies
 *
 * The orders are opposite on purpose, and each puts the unreachable state
 * first. Publishing marks the row only once the bytes are there, so a reader
 * following a published row never meets a 404; withdrawing stops serving the
 * URL before the delete, so a crash halfway leaves a photograph that is
 * unreachable rather than one that is public with nothing saying so. Where a
 * half-finished run is possible, both leave the safe half.
 *
 * The original is never involved: it is deleted when processing finishes and
 * is the only copy that ever held the camera's metadata. What is copied here
 * is the re-encoded WebP, which carries none.
 *
 * Both are idempotent. A second approval of an already-approved report, a
 * replayed job, a rerun after a partial failure — each re-copies or
 * re-deletes objects that are already in the state asked for, which both
 * disks accept without complaint.
 */
final class PublishIssueMedia
{
    /**
     * Make every processed photograph of this report reachable.
     *
     * A photograph still processing is skipped rather than waited for: the
     * decision is about the report, and holding a moderator's approval behind
     * a queue worker would be the wrong way round. ProcessImage leaves it
     * `ready` and private, and `backfill` below catches it.
     */
    public function publish(string $issueId): void
    {
        foreach ($this->photographs($issueId) as $media) {
            if ($media->status !== MediaStatus::Ready) {
                continue;
            }

            $this->copyOut($media);
        }
    }

    /**
     * Take every photograph of this report back out of public reach.
     *
     * Called on every decision that is not an approval — a rejection, and an
     * approval later reversed. A report that was published and is now flagged
     * must stop showing its photographs at the same moment it stops showing
     * its text, and the text is handled by the same decision.
     */
    public function withdraw(string $issueId): void
    {
        foreach ($this->photographs($issueId) as $media) {
            $this->copyBack($media);
        }
    }

    /**
     * Publish one photograph if its report already says it may be published.
     *
     * The race this closes: a citizen submits, a moderator approves within
     * the few seconds the queue takes, and the photograph becomes `ready`
     * after `publish` has already run and skipped it. Called by ProcessImage
     * at the end of its work, so the photograph that finished late joins the
     * report it belongs to instead of staying invisible until somebody
     * re-approves.
     */
    public function publishIfApproved(Media $media): void
    {
        $issue = $media->issue;

        if ($issue === null || ! $issue->moderation_state->isPubliclyVisible() || $media->status !== MediaStatus::Ready) {
            return;
        }

        $this->copyOut($media);
    }

    /**
     * @return iterable<Media>
     */
    private function photographs(string $issueId): iterable
    {
        return Media::query()->where('issue_id', $issueId)->orderBy('position')->get();
    }

    private function copyOut(Media $media): void
    {
        $private = Storage::disk((string) config('media.private_disk'));
        $public = Storage::disk((string) config('media.public_disk'));

        foreach ($media->variantKeys() as $key) {
            $bytes = $private->get($key);

            if ($bytes === null) {
                /*
                 * The row says the variant exists and the disk disagrees.
                 * Logged and skipped rather than thrown: one unreadable
                 * photograph must not undo a moderator's decision about the
                 * report, and the report is the thing being approved.
                 */
                Log::warning('A photograph variant is missing from private storage.', [
                    'media_id' => $media->id,
                    'key' => $key,
                ]);

                continue;
            }

            $public->put($key, $bytes);
        }

        if ($media->visibility !== MediaVisibility::Public) {
            $media->forceFill(['visibility' => MediaVisibility::Public->value])->save();
        }
    }

    private function copyBack(Media $media): void
    {
        if ($media->visibility === MediaVisibility::Public) {
            $media->forceFill(['visibility' => MediaVisibility::Private->value])->save();
        }

        $public = Storage::disk((string) config('media.public_disk'));

        foreach ($media->variantKeys() as $key) {
            try {
                $public->delete($key);
            } catch (Throwable $failure) {
                // Same reasoning as above, and worse to get wrong: the row
                // already says private, so the photograph is out of every
                // response whatever the bucket still holds.
                Log::warning('A photograph variant could not be removed from public storage.', [
                    'media_id' => $media->id,
                    'key' => $key,
                    'exception' => $failure->getMessage(),
                ]);
            }
        }
    }
}
