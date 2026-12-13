<?php

declare(strict_types=1);

namespace App\Modules\Staff\Enums;

/**
 * What a recusal can be about (docs/05 §9, D-002 rule 4).
 *
 * Three kinds, because a subject is matched against all of them at once: a
 * report in a ward, about a person, who belongs to a party. A recusal on any
 * one of those keeps the member of staff away from the item.
 *
 * `AdminUnit` is the ward or the municipality itself and covers everything
 * inside it — the blunt instrument, for "do not let this person moderate
 * their own ward at all".
 */
enum RecusalScope: string
{
    case Party = 'party';
    case Person = 'person';
    case AdminUnit = 'admin_unit';
}
