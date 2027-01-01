<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Queries;

use App\Modules\Corrections\Models\Correction;
use App\Modules\Corrections\Models\CorrectionNote;
use App\Modules\Issues\Enums\ModerationState;

/**
 * What has been corrected about one record, newest first (FR-COR-03).
 *
 * Only while the correction behind a note is still accepted: reopening one
 * takes its note down without anybody having to remember to.
 */
final class PublicCorrectionNotes
{
    private const SHOWN = 5;

    /**
     * @return list<array{corrected_at: string, summary: array{ne: string, en: string}}>
     */
    public function for(string $subjectType, string $subjectId): array
    {
        return array_values(CorrectionNote::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereIn('correction_id', Correction::query()
                ->where('state', ModerationState::Approved)
                ->select('id'))
            ->orderByDesc('created_at')
            ->limit(self::SHOWN)
            ->get()
            ->map(static fn (CorrectionNote $note): array => [
                'corrected_at' => $note->created_at->toIso8601String(),
                'summary' => ['ne' => $note->summary_ne, 'en' => $note->summary_en],
            ])
            ->all());
    }
}
