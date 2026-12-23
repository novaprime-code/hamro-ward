<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Exceptions\UploadRefused;
use App\Modules\Media\Models\Media;

/**
 * Claims uploaded photographs for the report they were taken for
 * (HW-E12-F01-T03; FR-MED-03).
 *
 * An upload and a submission are two requests, minutes apart, and between
 * them a photograph is a file in storage that belongs to nobody. This is what
 * ends that state, and the checks are all about the gap:
 *
 *  - **Uploaded by this account.** The upload endpoint records who sent each
 *    file. Without this check a submission could name any media id in the
 *    municipality and publish somebody else's photograph under its own
 *    report — ids are UUIDs, but "they would have to guess it" is not an
 *    access rule.
 *  - **Not already attached.** A photograph belongs to one report. Allowing
 *    a second claim would let a rejected report's picture reappear under a
 *    fresh one and be approved on the second attempt.
 *  - **Not failed.** A file that could not be processed has nothing to show;
 *    attaching it would put a permanently broken frame on the report.
 *
 * Nothing here looks at the tenant: the caller is already inside one, and
 * `Media` reads the municipality's own database, so a photograph uploaded in
 * another municipality is not findable from here at all. That is the same
 * boundary the object keys state, and it is checked by
 * MediaTenantPrefixTest rather than re-stated as a condition that could drift.
 *
 * Processing need NOT have finished. A citizen who submits the moment the
 * form allows it should not be held behind a queue worker; the photograph
 * arrives at the moderator a few seconds later, and nothing can publish it
 * before a human has looked at the report anyway.
 */
final class AttachMedia
{
    /**
     * @param  list<string>  $mediaIds  in the order the reporter arranged them
     * @return list<Media>
     *
     * @throws UploadRefused
     */
    public function handle(string $issueId, string $uploaderId, array $mediaIds): array
    {
        if ($mediaIds === []) {
            return [];
        }

        $limit = (int) config('media.max_per_issue');

        if (count($mediaIds) > $limit) {
            throw UploadRefused::tooManyPhotographs($limit);
        }

        if (count(array_unique($mediaIds)) !== count($mediaIds)) {
            throw UploadRefused::photographNotAvailable();
        }

        $attached = [];

        foreach ($mediaIds as $position => $mediaId) {
            $media = Media::query()->find($mediaId);

            if (
                $media === null
                || $media->uploaded_by_user_id !== $uploaderId
                || $media->issue_id !== null
                || $media->status === MediaStatus::Failed
            ) {
                /*
                 * One refusal for all four, deliberately. Telling a caller
                 * which of "no such photograph", "not yours", "already used"
                 * and "broken" applies would answer questions about media ids
                 * it has no business asking about.
                 */
                throw UploadRefused::photographNotAvailable();
            }

            $media->forceFill([
                'issue_id' => $issueId,
                'position' => $position,
            ])->save();

            $attached[] = $media;
        }

        return $attached;
    }
}
