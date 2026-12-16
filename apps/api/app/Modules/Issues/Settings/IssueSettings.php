<?php

declare(strict_types=1);

namespace App\Modules\Issues\Settings;

use App\Modules\Issues\Enums\ReportingScope;
use App\Modules\Tenancy\Settings\SettingKey;
use App\Modules\Tenancy\Settings\Settings;

/**
 * The settings the issue module reads (FR-ISS-10, docs/12 §12.4).
 *
 * A thin, named face over the generic settings reader, so that nothing in
 * this module passes a raw key around and a reader of SubmitIssue sees what
 * the check means rather than which table it comes from.
 */
final class IssueSettings
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * The kill switch, for the municipality currently open — or
     * platform-wide, when nothing is open or the platform itself is paused.
     *
     * Paused if EITHER is on; Settings::paused explains why that is not the
     * usual override rule.
     */
    public function submissionsPaused(): bool
    {
        return $this->settings->paused(SettingKey::IssuesSubmissionsPaused);
    }

    /**
     * Where a citizen may report in the municipality currently open
     * (FR-ACC-09, D-012, docs/12 §12.4).
     *
     * This one IS the override rule, unlike the kill switch above: a
     * municipality that sets `any_ward` means it, even while the platform
     * default is narrower. The scope describes how that municipality works,
     * and an operator who wants to narrow everything narrows the default and
     * leaves the exceptions alone.
     */
    public function reportingScope(): ReportingScope
    {
        $scope = $this->settings->value(SettingKey::IssuesReportingScope);

        return $scope instanceof ReportingScope ? $scope : ReportingScope::AnyWard;
    }

    /**
     * How long a ward must have been saved before it may be reported about
     * under `saved_wards_only` (§12.4 rule 1). Hours; zero is valid.
     */
    public function savedWardCooldownHours(): int
    {
        return (int) $this->settings->value(SettingKey::IssuesSavedWardCooldownHours);
    }

    /** What the receipt promises (docs/09 §5.5). */
    public function reviewHours(): int
    {
        return (int) config('issues.review_hours');
    }
}
