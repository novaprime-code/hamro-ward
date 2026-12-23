<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Http\Resources\MyIssueResource;
use App\Modules\Accounts\Http\Resources\SavedWardResource;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserIssueIndexEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/me/export — everything the account holds, as JSON
 * (docs/12 §15, HW-E30-F03-T03).
 *
 * The counterpart to deletion, and the reason deletion can be offered without
 * argument: a citizen can take their reports with them before they go.
 *
 * It opens no municipality. Central's index already holds the citizen's own
 * view of every report they have filed, which is exactly the view this
 * exports — and docs/12 §4.4 forbids a request handler from walking the
 * tenant databases, which is what "and all of their reports" would otherwise
 * mean. The export is therefore the same data as My reports, in one file.
 *
 * The same resources as the screens use, on purpose. An export built from its
 * own hand-written array is an export that drifts: a field added to the
 * screens next year would quietly be missing from it, and nobody would
 * notice, because nobody reads their own export twice.
 */
final class AccountExportController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        $wards = $user->wards()->with('ward.parent.parent')->orderBy('created_at')->get();

        $issues = UserIssueIndexEntry::query()
            ->where('user_id', $user->id)
            ->with('ward.parent.parent')
            ->orderBy('submitted_at')
            ->get();

        $payload = [
            'exported_at' => now()->toAtomString(),

            /*
             * Named so that a person opening the file can tell what it is and
             * what is NOT in it. An export that silently omits photographs or
             * a municipality that was unreachable would be worse than one
             * that says what it covers.
             */
            'about' => 'Everything Hamro Ward holds about this account: the profile, saved wards, and every report filed from it.',

            'profile' => [
                'display_name' => $user->display_name,
                'email' => $user->email,
                'preferred_locale' => $user->preferred_locale,
                'email_verified_at' => $user->email_verified_at?->toAtomString(),
                'status' => $user->status->value,
                'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
                'registered_at' => $user->created_at->toAtomString(),
                'last_login_at' => $user->last_login_at?->toAtomString(),
            ],

            'saved_wards' => SavedWardResource::collection($wards)->resolve(),
            'reports' => MyIssueResource::collection($issues)->resolve(),
        ];

        /*
         * Sent as a download rather than rendered: this is a file a person
         * keeps, and a browser that displays it inline invites them to leave
         * their own email address open in a tab.
         */
        return response()
            ->json($payload, 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'private, no-store')
            ->header('Content-Disposition', 'attachment; filename="hamro-ward-account.json"');
    }
}
