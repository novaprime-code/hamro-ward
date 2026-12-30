<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Models;

use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A reporter's one appeal against the refusal of their report (FR-ISS-15).
 *
 * @property string $id
 * @property string $issue_id
 * @property string $moderation_item_id
 * @property string $message
 * @property list<string> $refused_by staff who took part in the refusal
 * @property Carbon $created_at
 */
final class IssueAppeal extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    public const UPDATED_AT = null;

    public const MAX_MESSAGE = 1000;

    protected $table = 'issue_appeals';

    protected $fillable = ['issue_id', 'moderation_item_id', 'message', 'refused_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['refused_by' => 'array'];
    }
}
