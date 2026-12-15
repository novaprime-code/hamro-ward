<?php

declare(strict_types=1);

namespace App\Modules\Geography\Support;

use App\Modules\Geography\Models\AdminUnit;

/**
 * province/district/local-level, as every public URL spells it.
 *
 * One place, because two places drift: a page that builds this path by hand
 * and a page that builds it from the slug table would disagree the first time
 * a municipality is renamed, and the one that disagrees would be a link to
 * nowhere on a report's receipt.
 */
final class LocalLevelPath
{
    public static function of(AdminUnit $unit): string
    {
        return implode('/', array_filter([
            $unit->parent?->parent?->slug,
            $unit->parent?->slug,
            $unit->slug,
        ]));
    }
}
