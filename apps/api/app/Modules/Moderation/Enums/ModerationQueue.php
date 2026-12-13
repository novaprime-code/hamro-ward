<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Enums;

/**
 * Which queue an item waits in (docs/05 §8.1).
 *
 * One queue per kind of thing, not one queue per municipality: a moderator
 * works a queue filtered to the municipalities they have a membership in
 * (FR-MOD-01), and the membership is what scopes it, not the queue name.
 *
 * Only `Issues` has anything in it today. The other three are named here
 * because the column's CHECK names them, and a queue that exists in the
 * database but not in the enum is a queue nothing can read.
 */
enum ModerationQueue: string
{
    case Issues = 'issues';
    case Corrections = 'corrections';
    case Flags = 'flags';
    case Evidence = 'evidence';
}
