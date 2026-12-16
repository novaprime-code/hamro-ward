<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use Illuminate\Support\Carbon;

/**
 * The gate's answer: allowed, or refused with the reason §12.4 rule 2 asks
 * for and the moment the refusal stops being true.
 *
 * Two reasons and no more, because they are the two rules: the ward is not
 * saved, or it is saved but not long enough. They are not interchangeable to
 * the citizen — one is fixed by saving the ward, the other by waiting — and
 * the report flow shows a different thing for each (docs/09 §5.5).
 */
final class ReportingScopeDecision
{
    public const NOT_SAVED = 'ward_not_saved';

    public const IN_COOLDOWN = 'ward_in_cooldown';

    private function __construct(
        public readonly bool $allowed = true,
        public readonly ?string $reason = null,
        public readonly ?Carbon $availableFrom = null,
    ) {}

    /** The default construction is "allowed", so that a new caller fails open. */
    public static function allowed(): self
    {
        return new self;
    }

    public static function notSaved(): self
    {
        return new self(allowed: false, reason: self::NOT_SAVED);
    }

    public static function inCooldown(Carbon $availableFrom): self
    {
        return new self(allowed: false, reason: self::IN_COOLDOWN, availableFrom: $availableFrom);
    }
}
