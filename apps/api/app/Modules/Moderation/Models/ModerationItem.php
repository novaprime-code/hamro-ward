<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Models;

use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Moderation\Enums\ModerationDecisionType;
use App\Modules\Moderation\Enums\ModerationQueue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One piece of moderation work (docs/05 §8.1, FR-MOD-01).
 *
 * The item is the work, not the content: which queue, who has it, when it is
 * due, whether it needs a second pair of eyes. `state` mirrors the subject's
 * own moderation state so that a queue can be listed without joining to four
 * kinds of subject — the subject's column stays the truth.
 *
 * @property string $id
 * @property ModerationSubject $subject_type
 * @property string $subject_id
 * @property ModerationQueue $queue
 * @property ModerationState $state
 * @property bool $is_restricted
 * @property string|null $ward_id
 * @property int $priority
 * @property string|null $assigned_to
 * @property Carbon|null $due_at
 */
final class ModerationItem extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    protected $table = 'moderation_items';

    /** @var list<string> */
    protected $fillable = [
        'subject_type',
        'subject_id',
        'queue',
        'state',
        'is_restricted',
        'ward_id',
        'priority',
        'assigned_to',
        'due_at',
    ];

    protected function casts(): array
    {
        return [
            'subject_type' => ModerationSubject::class,
            'queue' => ModerationQueue::class,
            'state' => ModerationState::class,
            'is_restricted' => 'boolean',
            'priority' => 'integer',
            'due_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<ModerationDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(ModerationDecision::class, 'moderation_item_id');
    }

    /**
     * Still to be decided. `flagged` and `needs_review` are open, not
     * finished: something was done to the item but nobody has settled it.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('state', [
            ModerationState::Pending->value,
            ModerationState::NeedsReview->value,
            ModerationState::Flagged->value,
        ]);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, [
            ModerationState::Pending,
            ModerationState::NeedsReview,
            ModerationState::Flagged,
        ], true);
    }

    /**
     * The proposal nobody has answered yet, or null.
     *
     * Derived from the log rather than stored, which is the point: the
     * append-only decisions ARE the state of the two-person path, so there is
     * no second copy of "waiting on X" to fall out of step. Anything newer
     * than the proposal — a confirmation, a declined one, a flag — ends the
     * wait by being newer.
     *
     * `created_at` alone is not an ordering: two rows written in the same
     * transaction share the clock, so `id` breaks the tie. It is an arbitrary
     * tiebreak, but a stable one, and the alternative is a last() that
     * changes between reads.
     */
    public function latestDecision(): ?ModerationDecision
    {
        return $this->decisions()->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    public function pendingProposal(): ?ModerationDecision
    {
        $latest = $this->latestDecision();

        return $latest?->decision === ModerationDecisionType::RequestSecondApproval ? $latest : null;
    }

    public function awaitsConfirmation(): bool
    {
        return $this->pendingProposal() !== null;
    }

    /** Past its target turnaround, and still nobody's decision (FR-MOD-05). */
    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->due_at !== null && $this->due_at->isPast();
    }
}
