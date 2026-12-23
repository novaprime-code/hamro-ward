<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Support\Turnstile;
use App\Modules\Geography\Support\PublishedWard;
use App\Modules\Issues\Actions\SubmitIssue;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LocationPrecision;
use App\Modules\Issues\Models\TenantIssueCategory;
use App\Modules\Issues\Settings\IssueSettings;
use App\Modules\Issues\Support\ClientFingerprint;
use App\Modules\Media\Exceptions\UploadRefused;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/v1/wards/{province}/{district}/{local_level}/{ward}/issues
 * — a citizen reports a problem (`HW-E11-F01-T02`, FR-ISS-01, docs/09 §5.5).
 *
 * The ward is named the way every other ward in this API is named, by slug
 * path and number, and ResolveTenant has already turned the municipality
 * segment into a database connection. So the report cannot be filed against a
 * ward in one municipality while being written into another's database: there
 * is only one municipality in play, and the URL is it.
 *
 * What this class does NOT decide: whether the account may report, whether the
 * platform is accepting reports, and whether the citizen is inside their
 * limits. All three are in SubmitIssue, because a report entered by staff from
 * a phone call must pass the same checks.
 *
 * The response is the receipt (FR-ISS-04): the tracking code and how long
 * review usually takes. It carries no id of the stored row and nothing about
 * the reporter — a receipt is proof that we have it, not a key to it.
 */
final class IssueSubmissionController
{
    public function __invoke(
        Request $request,
        SubmitIssue $submit,
        IssueSettings $settings,
        Turnstile $turnstile,
    ): JsonResponse {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');

        $user = $request->user();

        // The admin host's session is a staff account, which has no citizen
        // profile: the same 404 /api/v1/me gives.
        abort_unless($user instanceof User, 404);

        $ward = PublishedWard::numbered((int) $request->route('ward'));

        $validated = $request->validate([
            /*
             * Validated against the municipality's OWN replica of the
             * catalogue, not against the central list: the foreign key is to
             * the replica, so a category that exists centrally but has not
             * reached this tenant yet would pass validation and then fail as
             * a 500 on insert.
             */
            'category_key' => [
                'required', 'string',
                Rule::exists(TenantIssueCategory::class, 'key')->where('is_active', true),
            ],

            // The same bounds as the database's CHECK constraints (docs/05
            // §6.2). Stated twice so the citizen gets a sentence they can act
            // on rather than a 500, and the rule stays true whatever writes.
            'title' => ['required', 'string', 'min:5', 'max:120'],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'language' => ['required', Rule::enum(IssueLanguage::class)],

            /*
             * Location is optional, and its two halves are not: a latitude
             * with no longitude is not half a position, it is a bug in the
             * client. Nepal's bounding box is the range check — a report at
             * 51°N is not a Nepali ward, whatever the ward segment said.
             */
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:26.3,30.5'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:80.0,88.3'],
            'location_public_precision' => ['sometimes', Rule::enum(LocationPrecision::class)],
            'location_text' => ['nullable', 'string', 'max:200'],

            /*
             * The photographs, as ids from the upload endpoint, in the order
             * the reporter arranged them (HW-E12-F01-T03). Only the shape is
             * checked here; whether each one exists, belongs to this account
             * and is still unattached is AttachMedia's, inside the same
             * transaction as the report.
             */
            'media_ids' => ['sometimes', 'array', 'max:'.(int) config('media.max_per_issue')],
            'media_ids.*' => ['uuid'],

            'turnstile_token' => ['sometimes', 'nullable', 'string'],
        ]);

        /*
         * The bot check, as on sign-up (docs/09 §5.5 step 4). Off wherever no
         * secret is configured, and forgiving of a Cloudflare outage — see
         * Turnstile for why that is the right failure for a form that also
         * has rate limits and a verified account behind it.
         */
        if (! $turnstile->verify($validated['turnstile_token'] ?? null, $request->ip())) {
            throw ValidationException::withMessages([
                'turnstile_token' => 'That check did not pass. Please try again.',
            ]);
        }

        /** @var list<string> $mediaIds */
        $mediaIds = array_values($validated['media_ids'] ?? []);

        try {
            $issue = $submit->handle(
                tenant: $tenant,
                user: $user,
                ward: $ward,
                input: [
                    'category_key' => $validated['category_key'],
                    'title' => $validated['title'],
                    'description' => $validated['description'],
                    'language' => IssueLanguage::from($validated['language']),
                    'latitude' => isset($validated['latitude']) ? (float) $validated['latitude'] : null,
                    'longitude' => isset($validated['longitude']) ? (float) $validated['longitude'] : null,
                    'location_public_precision' => isset($validated['location_public_precision'])
                        ? LocationPrecision::from($validated['location_public_precision'])
                        : LocationPrecision::Approximate,
                    'location_text' => $validated['location_text'] ?? null,
                    'media_ids' => $mediaIds,
                ],
                fingerprint: ClientFingerprint::of($request),
            );
        } catch (UploadRefused $refusal) {
            /*
             * A photograph that cannot be attached is a fault in the form's
             * own state, not in the report: the citizen's words are fine and
             * the picture is the thing to fix. 422 against the field, with
             * the action's sentence, so the form can mark the gallery rather
             * than the whole submission.
             */
            throw ValidationException::withMessages(['media_ids' => $refusal->getMessage()]);
        }

        return response()->json([
            'data' => [
                'public_id' => $issue->public_id,
                'moderation_state' => $issue->moderation_state->value,
                'lifecycle_status' => $issue->lifecycle_status->value,
                'submitted_at' => $issue->submitted_at->toIso8601String(),
                'review_hours' => $settings->reviewHours(),
                'ward_number' => $ward->ward_number,
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }
}
