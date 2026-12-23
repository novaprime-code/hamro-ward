<?php

declare(strict_types=1);

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Accounts\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Issues\Support\TrackingCodeTenant;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The bytes of a photograph that is not public yet (HW-E12-F01-T03).
 *
 * A pending report's photographs have to be visible to exactly two kinds of
 * person — the moderator deciding the report, and the citizen who sent it —
 * and to nobody else. The published ones are served straight from the public
 * bucket and never come through here.
 *
 * WHY NOT A SIGNED URL. A pre-signed link to the private bucket would be
 * shorter code and is the usual answer, and it is the wrong one here: the
 * link outlives the page it was put on, works for whoever it is forwarded to,
 * and keeps working after a rejection. Streaming through the API means the
 * question "may you see this?" is asked on every single request, by the
 * session, against the row — so a rejected report's photograph stops being
 * readable the moment it is rejected, and a link copied out of a moderator's
 * browser is worth nothing in anyone else's.
 *
 * The cost is that the bytes pass through the application. These are WebP
 * variants of at most 1,600px seen by one moderator and one reporter, which
 * is not a volume worth trading the property above for.
 */
final class PhotographController
{
    public function __construct(private readonly TenantManager $tenancy) {}

    /**
     * A moderator's view, inside the municipality they are working.
     *
     * ResolveStaffTenant has already refused anyone without a live membership
     * here, so what is left to check is that the photograph belongs to this
     * municipality — which it does by virtue of being found in its database
     * — and that it belongs to a report at all. An unattached upload is
     * nobody's to look at: it is a file somebody sent that no report has
     * claimed, and a moderator has no item in front of them for it.
     */
    public function staff(Request $request, string $tenantKey, string $media, string $variant): StreamedResponse
    {
        $photograph = Media::query()->find($media);

        if ($photograph === null || $photograph->issue_id === null) {
            throw new NotFoundHttpException('No such photo.');
        }

        return $this->stream($photograph, $variant);
    }

    /**
     * The reporter's own view, by the tracking code on their receipt.
     *
     * The same ownership check as the report itself, in the municipality's
     * own database rather than against central's index, and for the same
     * reason: a cache must not be what decides who may read something. The
     * code has to name a report that is theirs AND the photograph has to
     * belong to that report, so a valid code of one's own cannot be used to
     * read a photograph from somebody else's.
     */
    public function mine(Request $request, string $publicId, string $media, string $variant): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        $normalised = IssuePublicId::normalise($publicId);

        if ($normalised === null) {
            throw new NotFoundHttpException('You have no report with that code.');
        }

        [$tenant] = TrackingCodeTenant::for(
            $normalised,
            mustBePublished: false,
            notFound: 'You have no report with that code.',
        );

        return $this->tenancy->run($tenant, function () use ($normalised, $user, $media, $variant): StreamedResponse {
            $issue = Issue::query()->where('public_id', $normalised)->first();

            if (! $issue instanceof Issue || $issue->reporter_user_id !== $user->id) {
                throw new NotFoundHttpException('You have no report with that code.');
            }

            $photograph = Media::query()->where('issue_id', $issue->id)->whereKey($media)->first();

            if ($photograph === null) {
                throw new NotFoundHttpException('No such photo.');
            }

            return $this->stream($photograph, $variant);
        });
    }

    /**
     * Send one variant from the private disk.
     *
     * `no-store`, always. This is a photograph whose whole point is that it
     * is not public yet; a shared cache holding it — or a browser handing it
     * back after the session ended — would be the one thing this endpoint
     * exists to prevent.
     */
    private function stream(Media $photograph, string $variant): StreamedResponse
    {
        if ($photograph->status !== MediaStatus::Ready) {
            // Still being processed, or it failed. Either way there is
            // nothing to send, and the resource already said which.
            throw new NotFoundHttpException('That photo is not ready.');
        }

        $details = $photograph->variants[$variant] ?? null;

        if (! is_array($details) || ! isset($details['key']) || ! is_string($details['key'])) {
            throw new NotFoundHttpException('No such size of that photo.');
        }

        $disk = Storage::disk((string) config('media.private_disk'));
        $key = $details['key'];

        if (! $disk->exists($key)) {
            throw new NotFoundHttpException('No such photo.');
        }

        return $disk->response($key, null, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
