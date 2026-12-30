<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Http\Controllers;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Support\Turnstile;
use App\Modules\Corrections\Actions\SubmitCorrection;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Issues\Support\ClientFingerprint;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/corrections/{province}/{district}/{local_level}
 * — "there is a mistake on this page" (`HW-E15-F01-T01`, FR-COR-02).
 *
 * **No authentication.** A correction is the one write on this platform that
 * does not need an account (docs/05 §8.3), and that is deliberate: the reader
 * most likely to notice that a ward office's phone number is wrong is
 * somebody who tried to ring it, and making them register first is how a
 * correction does not get sent. Turnstile and the limits carry the weight an
 * account would have carried, and nothing a correction says is public — a
 * moderator reads every one.
 *
 * **The municipality is in the URL, not in the body.** The same shape as the
 * upload and report endpoints, so ResolveTenant opens the right database
 * before this method runs and a correction cannot be filed about one
 * municipality while being written into another's. A page that belongs to no
 * municipality — About, the privacy notice, the landing page — has no
 * municipality to put in the URL, which is why the form asks the reader to
 * choose one (`D-094`).
 *
 * The response is the receipt (`HW-E15-F01-T02`): a tracking code and nothing
 * else about the row. A correction is not a public record, so there is
 * nothing to look up with it — it is what a reader quotes in an email asking
 * what happened, which is the whole reason a code exists on something they
 * cannot otherwise see.
 */
final class CorrectionSubmissionController
{
    public function __invoke(
        Request $request,
        SubmitCorrection $submit,
        Turnstile $turnstile,
    ): JsonResponse {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        $validated = $request->validate([
            /*
             * The page the reader was on. A path on this site, not a free
             * URL: it is shown to a moderator who will click it, and an
             * off-site link in a queue is an unreviewed link somebody on the
             * rota will open. It is also what the subject is resolved from.
             */
            'page_url' => ['required', 'string', 'max:2048', 'starts_with:/'],

            'message' => ['required', 'string', 'min:1', 'max:'.(int) config('corrections.max_message_length')],

            /*
             * A source backs a correction up, and the Sources page already
             * tells readers that a correction with one is dealt with first.
             * Off-site by nature — it is somebody else's document — so unlike
             * page_url it is a real URL, and it is stored rather than
             * followed by anything automatic.
             */
            'suggested_source_url' => ['sometimes', 'nullable', 'string', 'url:http,https', 'max:2048'],

            /*
             * Only read when nobody is signed in; the action drops it
             * otherwise. Optional even then: a reader who wants to say "this
             * is wrong" and walk away should be able to. An email address and
             * nothing else, because a reply by email is all that is sent.
             */
            'reporter_contact' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],

            'turnstile_token' => ['sometimes', 'nullable', 'string'],
        ]);

        /*
         * The bot check, as on sign-up and on the report form. It matters
         * more here than anywhere else, because this is the only write with
         * no account behind it — so it is the only form where Turnstile and
         * the limits are the whole of the defence.
         */
        if (! $turnstile->verify($validated['turnstile_token'] ?? null, $request->ip())) {
            throw ValidationException::withMessages([
                'turnstile_token' => 'That check did not pass. Please try again.',
            ]);
        }

        $user = $request->user();

        $correction = $submit->handle(
            tenant: $tenant,
            // A staff session on the admin host is not a citizen account, and
            // a correction from one is recorded as what it is: anonymous.
            userId: $user instanceof User ? $user->id : null,
            input: [
                'page_url' => $validated['page_url'],
                'message' => $validated['message'],
                'suggested_source_url' => $validated['suggested_source_url'] ?? null,
                'reporter_contact' => $validated['reporter_contact'] ?? null,
            ],
            fingerprint: ClientFingerprint::of($request),
            municipalityPath: $this->municipalityPath($request),
        );

        return $this->receipt($correction);
    }

    private function municipalityPath(Request $request): string
    {
        return implode('/', [
            (string) $request->route('province'),
            (string) $request->route('district'),
            (string) $request->route('local_level'),
        ]);
    }

    private function receipt(Correction $correction): JsonResponse
    {
        return response()->json([
            'data' => [
                'public_id' => $correction->public_id,
                'state' => $correction->state->value,
                'submitted_at' => $correction->created_at->toIso8601String(),
                /*
                 * The target turnaround for this queue, so the receipt can
                 * say how long it usually takes rather than leaving a reader
                 * to wonder. Read from the same config the queue item's due
                 * date is set from, so the two cannot promise different
                 * things.
                 */
                'review_hours' => (int) (((array) config('moderation.turnaround_hours', []))['corrections'] ?? 72),
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
