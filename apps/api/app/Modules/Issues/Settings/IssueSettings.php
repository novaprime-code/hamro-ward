<?php

declare(strict_types=1);

namespace App\Modules\Issues\Settings;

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

    /** What the receipt promises (docs/09 §5.5). */
    public function reviewHours(): int
    {
        return (int) config('issues.review_hours');
    }
}
