<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Actions\RequestAccountDeletion;
use App\Modules\Accounts\Enums\UserStatus;
use App\Modules\Accounts\Models\User;
use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * DELETE /api/v1/me — a citizen asks to leave (docs/12 §15,
 * HW-E30-F03-T03).
 *
 * The password is asked for again rather than trusting the session. A session
 * cookie on a shared or borrowed phone is enough to read the account; it must
 * not be enough to end it, because this is the one action nobody can undo for
 * them.
 *
 * Rate limited on top of that, because an unlimited password check against a
 * known account is an oracle: the attacker already has the session, and this
 * endpoint would otherwise tell them the password one guess at a time.
 */
final class AccountDeletionController
{
    private const ATTEMPTS = 5;

    private const DECAY = 900;

    public function __invoke(Request $request, RequestAccountDeletion $delete): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        /*
         * Asking twice is a thing a worried person does, and the second ask
         * should read as "yes, that is already happening" rather than as an
         * error or as a second deletion.
         */
        if ($user->status === UserStatus::DeletedPending) {
            return $this->accepted($user);
        }

        $request->validate(['password' => ['required', 'string']]);

        $key = 'account-deletion:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            return Problem::response(
                'too-many-attempts',
                'Too many attempts',
                429,
                'Too many attempts. Try again later.',
                ['reason' => 'too_many_attempts'],
                ['Retry-After' => (string) RateLimiter::availableIn($key)],
            );
        }

        if (! Hash::check((string) $request->string('password'), (string) $user->password)) {
            RateLimiter::hit($key, self::DECAY);

            return Problem::response(
                'password-incorrect',
                'Password incorrect',
                422,
                'That password is not correct.',
                ['reason' => 'password_incorrect'],
            );
        }

        RateLimiter::clear($key);

        $delete->handle($user, $request->header('X-Request-Id'));

        /*
         * The session this request arrived on was deleted along with the
         * others. Forgetting it here too stops this same request writing it
         * back when the response is sent, which would leave the browser
         * signed in to an account that is on its way out.
         */
        if ($request->hasSession()) {
            $request->session()->flush();
        }

        return $this->accepted($user->refresh());
    }

    /**
     * 202, not 204: the account is not gone yet, and saying so in the status
     * code is more honest than a silent success for something that finishes
     * over the next seven days.
     */
    private function accepted(User $user): JsonResponse
    {
        return response()->json([
            'data' => [
                'status' => $user->status->value,
                'requested_at' => $user->deletion_requested_at?->toAtomString(),
                'completes_after' => $user->deletion_requested_at?->addDays(7)->toAtomString(),
            ],
        ], 202)->header('Cache-Control', 'private, no-store');
    }
}
