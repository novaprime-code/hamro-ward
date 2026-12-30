<?php

declare(strict_types=1);

namespace App\Modules\Issues\Enums;

use App\Modules\Moderation\Enums\RejectionReason;

/**
 * Why a reader thinks a published report should not be public (FR-ISS-13,
 * docs/05 §6.5).
 *
 * The reader's vocabulary, not the moderator's: nobody should need to know
 * what "outside ward scope" means to say that something is wrong.
 */
enum FlagReason: string
{
    case Inaccurate = 'inaccurate';
    case PersonalData = 'personal_data';
    case Abusive = 'abusive';
    case Spam = 'spam';
    case Other = 'other';

    /** `other` is only useful if it says what. */
    public function needsDetails(): bool
    {
        return $this === self::Other;
    }

    /**
     * The nearest reason in the moderation log's own fixed list, for the
     * decision recorded against the report when a flag is upheld.
     */
    public function asRejectionReason(): RejectionReason
    {
        return match ($this) {
            self::PersonalData => RejectionReason::PersonalData,
            self::Abusive => RejectionReason::UnsafeContent,
            self::Spam => RejectionReason::Spam,
            self::Inaccurate, self::Other => RejectionReason::Other,
        };
    }
}
