<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Models;

use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\RejectionReason;
use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a moderator did, and when (docs/05 §8.2, FR-MOD-02).
 *
 * Append-only in the database, with no `updated_at` here, because the value
 * of the record is that it cannot be tidied up afterwards. A decision that
 * turns out to be wrong is answered by another decision, not by editing this
 * one.
 *
 * `actor_staff_id` names a central staff account and has no foreign key:
 * staff are central because one person moderates several municipalities
 * (docs/12 §13).
 *
 * @property string $id
 * @property string $moderation_item_id
 * @property ModerationDecisionType $decision
 * @property ModerationDecisionType|null $proposes
 * @property RejectionReason|null $reason_code
 * @property string|null $note
 * @property string $actor_staff_id
 * @property Carbon $created_at
 */
final class ModerationDecision extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    protected $table = 'moderation_decisions';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['moderation_item_id', 'decision', 'proposes', 'reason_code', 'note', 'actor_staff_id'];

    protected function casts(): array
    {
        return [
            'decision' => ModerationDecisionType::class,
            'proposes' => ModerationDecisionType::class,
            'reason_code' => RejectionReason::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ModerationItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ModerationItem::class, 'moderation_item_id');
    }
}
