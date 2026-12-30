<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Models;

use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The public "corrected on" line on a ward or person page (FR-COR-03).
 *
 * @property string $id
 * @property string $correction_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $summary_ne
 * @property string $summary_en
 * @property string $written_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class CorrectionNote extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    public const MAX_SUMMARY = 300;

    protected $table = 'correction_notes';

    protected $fillable = ['correction_id', 'subject_type', 'subject_id', 'summary_ne', 'summary_en', 'written_by'];
}
