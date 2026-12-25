<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Enums;

/**
 * What has become of an alert (`HW-E14-F05-T01`).
 *
 * Deliberately NOT ModerationState. An alert is not content awaiting a
 * verdict: nothing is published or refused by answering one, and "approved"
 * or "rejected" would read as a judgement on the reports rather than on the
 * warning about them. The two words a moderator wants are "yes, I have looked
 * at this" and "no, this is normal here".
 */
enum VelocityAlertState: string
{
    case Open = 'open';

    /** Looked at, and the reports are being dealt with. */
    case Acknowledged = 'acknowledged';

    /** Looked at, and the jump was ordinary for this ward. */
    case Dismissed = 'dismissed';
}
