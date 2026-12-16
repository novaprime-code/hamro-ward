<?php

declare(strict_types=1);

namespace App\Modules\Issues\Enums;

/**
 * Where a citizen may report (D-012; FR-ACC-09, docs/12 §12.4).
 *
 * Not a permission and not a moderation state: a municipality's answer to
 * "whose problems are these?". `any_ward` is the product's own position —
 * somebody passing through a ward can report the hole they fell into — and
 * `saved_wards_only` is the exception an operator turns on when that position
 * is being abused: coordinated brigading from outside a ward, a harassment
 * campaign, or a municipality's request during a sensitive period (§12.4).
 *
 * It is a setting rather than a build-time choice because the abuse it
 * answers arrives suddenly, in one municipality, and leaves again.
 */
enum ReportingScope: string
{
    /** The default, everywhere, until somebody narrows it. */
    case AnyWard = 'any_ward';

    /** Only wards this citizen saved, at least the cooldown ago (§12.4 rule 1). */
    case SavedWardsOnly = 'saved_wards_only';

    /**
     * Whether this scope asks anything of the reporter's tie to the ward.
     *
     * Named rather than compared inline so that a third scope — "the
     * municipality's own wards only", say — cannot be added without every
     * caller being made to think about it.
     */
    public function requiresSavedWard(): bool
    {
        return match ($this) {
            self::AnyWard => false,
            self::SavedWardsOnly => true,
        };
    }
}
