<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Enums;

/**
 * What an item is about (docs/05 §3, the morph map's short keys).
 *
 * The same vocabulary the outbox and the audit trail use for `subject_type`,
 * so one report reads as the same thing in all three.
 */
enum ModerationSubject: string
{
    case Issue = 'issue';
    case Correction = 'correction';
    case ContentFlag = 'content_flag';
    case PromiseEvidence = 'promise_evidence';

    public function queue(): ModerationQueue
    {
        return match ($this) {
            self::Issue => ModerationQueue::Issues,
            self::Correction => ModerationQueue::Corrections,
            self::ContentFlag => ModerationQueue::Flags,
            self::PromiseEvidence => ModerationQueue::Evidence,
        };
    }
}
