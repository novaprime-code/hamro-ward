<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Jobs;

use App\Modules\Accounts\Enums\UserStatus;
use App\Modules\Accounts\Models\User;
use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Notifications\CorrectionDecided;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\TenantManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Tells whoever sent a correction what was decided (HW-E15-F02-T02).
 *
 * Its own job, not part of the decision: a mail server that is down must not
 * stop a moderator, and it must not hold up the outbox either.
 *
 * Once per correction (`D-129`), and the address left on the form is erased
 * with it. An address kept in case the decision changes is an address kept
 * for something nobody was asked about.
 */
final class TellCorrectionSender implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(
        public readonly string $tenantId,
        public readonly string $correctionId,
    ) {}

    public function handle(TenantManager $tenancy): void
    {
        $tenant = Tenant::query()->find($this->tenantId);

        if ($tenant === null) {
            return;
        }

        $tenancy->run($tenant, function (): void {
            $correction = Correction::query()->find($this->correctionId);

            if ($correction === null || $correction->reply_sent_at !== null || ! $this->isSettled($correction)) {
                return;
            }

            [$address, $locale] = $this->whereToWrite($correction);

            if ($address === null) {
                return;
            }

            Notification::route('mail', $address)->notifyNow(new CorrectionDecided(
                publicId: $correction->public_id,
                outcome: $correction->state,
                pagePath: $correction->page_url,
                locale: $locale,
            ));

            $correction->forceFill(['reply_sent_at' => now(), 'reporter_contact' => null])->save();
        }, allowInactive: true);
    }

    private function isSettled(Correction $correction): bool
    {
        return in_array($correction->state, [
            ModerationState::Approved,
            ModerationState::Rejected,
            ModerationState::Archived,
        ], true);
    }

    /**
     * An account's own address, if it is still in use and confirmed; otherwise
     * what was typed on the form, when that is an email address. The form used
     * to accept anything, so a phone number may still be in there.
     *
     * @return array{0: string|null, 1: string}
     */
    private function whereToWrite(Correction $correction): array
    {
        // The language of the page they were reading.
        $locale = str_starts_with($correction->page_url, '/en') ? 'en' : 'ne';

        if ($correction->reporter_user_id !== null) {
            $user = User::query()->find($correction->reporter_user_id);

            return $user !== null && $user->status === UserStatus::Active && $user->hasVerifiedEmail()
                ? [$user->email, $user->preferred_locale === 'en' ? 'en' : 'ne']
                : [null, $locale];
        }

        $contact = trim((string) $correction->reporter_contact);

        return [filter_var($contact, FILTER_VALIDATE_EMAIL) === false ? null : $contact, $locale];
    }
}
