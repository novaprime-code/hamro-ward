<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Enums;

/**
 * Why something was refused (FR-MOD-06, docs/04 editorial policy).
 *
 * A FIXED LIST, not free text, and required on every refusal. Three things
 * depend on it: a citizen gets a reason they can act on rather than silence,
 * the same kind of content gets refused the same way by different moderators,
 * and "what are we rejecting most?" is a question with an answer.
 *
 * `AccusesNamedPerson` is the one the product is most shaped around: Hamro
 * Ward is about problems, not people (docs/03 §2), so a report that accuses
 * somebody by name is refused even when it is true.
 *
 * `Other` exists because a fixed list that cannot express a real case gets
 * worked around by picking the nearest wrong code, which is worse than
 * admitting the gap. A note is expected with it.
 */
enum RejectionReason: string
{
    case AccusesNamedPerson = 'accuses_named_person';
    case PersonalData = 'personal_data';
    case Spam = 'spam';
    case Duplicate = 'duplicate';
    case OutsideWardScope = 'outside_ward_scope';
    case UnsafeContent = 'unsafe_content';
    case NotACivicIssue = 'not_a_civic_issue';
    case Other = 'other';

    public function needsANote(): bool
    {
        return $this === self::Other;
    }
}
