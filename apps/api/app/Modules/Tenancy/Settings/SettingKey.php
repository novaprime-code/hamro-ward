<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Settings;

/**
 * Every setting an operator admin may change at runtime (docs/12 §12.4).
 *
 * An allowlist, not a free-form key-value store. Both settings tables have a
 * `key text PRIMARY KEY` column and would accept anything; an endpoint that
 * wrote whatever a URL named would let a typo create `issues.submisions_paused`,
 * which reads as a setting, stores cleanly, and changes nothing — the worst
 * kind of failure for a kill switch.
 *
 * Adding a setting means a case here with its default and its type. Nothing
 * else in the application reads these tables by raw key.
 */
enum SettingKey: string
{
    /**
     * The submission kill switch (FR-ISS-10, HW-E11-F01-T04). Platform-wide
     * here, per municipality as a tenant override; see Settings::paused for
     * why the two are OR-ed rather than overridden.
     */
    case IssuesSubmissionsPaused = 'issues.submissions_paused';

    /** False, everywhere, until somebody turns it on. */
    public function default(): bool
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => false,
        };
    }

    /** May one municipality set its own value, or is this platform-only? */
    public function isTenantOverridable(): bool
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => true,
        };
    }

    /**
     * Laravel validation rules for a submitted value. The value arrives as
     * JSON from a staff client and is stored as jsonb, so a boolean setting
     * that accepted the string "false" would store something truthy.
     *
     * @return list<string>
     */
    public function rules(): array
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => ['required', 'boolean'],
        };
    }

    /** The stored jsonb value, in the type this setting is defined to hold. */
    public function cast(mixed $value): bool
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => (bool) $value,
        };
    }
}
