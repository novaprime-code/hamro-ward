<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Settings;

use App\Modules\Issues\Enums\ReportingScope;
use Illuminate\Validation\Rule;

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
 *
 * The value type is per setting, not per table: `value` is `jsonb` in both
 * databases, so a boolean, a string and an integer all store and read back
 * cleanly. `cast()` is what decides which of them a given key holds, and it is
 * the only place that decides it.
 */
enum SettingKey: string
{
    /**
     * The submission kill switch (FR-ISS-10, HW-E11-F01-T04). Platform-wide
     * here, per municipality as a tenant override; see Settings::paused for
     * why the two are OR-ed rather than overridden.
     */
    case IssuesSubmissionsPaused = 'issues.submissions_paused';

    /**
     * Where a citizen may report (FR-ACC-09, D-012, HW-E30-F02-T03). Unlike
     * the kill switch this one IS an override: it describes how a
     * municipality works, so its own answer outranks the platform default in
     * both directions (§12.4).
     */
    case IssuesReportingScope = 'issues.reporting_scope';

    /**
     * How long a ward must have been saved before a citizen may report about
     * it under `saved_wards_only` (§12.4 rule 1). Hours, 0–720: zero means
     * the scope is on but the delay is not, which is a legitimate setting —
     * the ward must be saved, just not in advance.
     *
     * Read only when the scope requires a saved ward; stored regardless, so
     * that turning the scope on does not also mean choosing a number in the
     * same breath.
     */
    case IssuesSavedWardCooldownHours = 'issues.saved_ward_cooldown_hours';

    /** The value in force wherever nobody has set one (docs/12 §12.4). */
    public function default(): mixed
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => false,
            self::IssuesReportingScope => ReportingScope::AnyWard,
            self::IssuesSavedWardCooldownHours => 72,
        };
    }

    /** May one municipality set its own value, or is this platform-only? */
    public function isTenantOverridable(): bool
    {
        return match ($this) {
            self::IssuesSubmissionsPaused,
            self::IssuesReportingScope,
            self::IssuesSavedWardCooldownHours => true,
        };
    }

    /**
     * Laravel validation rules for a submitted value. The value arrives as
     * JSON from a staff client and is stored as jsonb, so a boolean setting
     * that accepted the string "false" would store something truthy.
     *
     * @return list<mixed>
     */
    public function rules(): array
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => ['required', 'boolean'],
            self::IssuesReportingScope => ['required', 'string', Rule::enum(ReportingScope::class)],
            /*
             * The ceiling is 720 hours — thirty days — because beyond that
             * the cooldown stops being a cooldown and becomes a ban on
             * reporting in a ward somebody has just moved to.
             */
            self::IssuesSavedWardCooldownHours => ['required', 'integer', 'min:0', 'max:720'],
        };
    }

    /**
     * The stored jsonb value, in the type this setting is defined to hold.
     *
     * Defensive about nonsense on purpose: a row written by an older version
     * of this enum, or by hand, must read back as something the application
     * can work with rather than taking a request down. An unrecognised scope
     * falls back to the default, which is the permissive one — a municipality
     * whose setting became unreadable should not silently start refusing
     * reports.
     */
    public function cast(mixed $value): mixed
    {
        return match ($this) {
            self::IssuesSubmissionsPaused => (bool) $value,
            self::IssuesReportingScope => $this->scope($value),
            self::IssuesSavedWardCooldownHours => max(0, min(720, (int) $value)),
        };
    }

    /** The value as it goes into jsonb and into an API response. */
    public function toStorage(mixed $value): mixed
    {
        $cast = $this->cast($value);

        return $cast instanceof ReportingScope ? $cast->value : $cast;
    }

    private function scope(mixed $value): ReportingScope
    {
        if ($value instanceof ReportingScope) {
            return $value;
        }

        return ReportingScope::tryFrom(is_string($value) ? $value : '')
            ?? ReportingScope::AnyWard;
    }
}
