<?php

declare(strict_types=1);

namespace App\Modules\Staff\Models;

use App\Modules\Staff\Enums\RecusalScope;
use App\Modules\Tenancy\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One subject a member of staff must not moderate or verify (docs/05 §9,
 * docs/01 §8.2 rule 4).
 *
 * There is no `updated_at` and no revocation column: a recusal is added and,
 * if it was wrong, removed, and both are audited. The reason it is not
 * soft-revoked like a membership is that nothing needs to read a recusal as
 * it stood last month — a moderation decision records who made it and when,
 * and whether they should have is answered from the audit trail.
 *
 * @property string $id
 * @property string $staff_user_id
 * @property RecusalScope $scope
 * @property string $scope_id
 * @property string|null $reason
 * @property string $created_by
 * @property Carbon $created_at
 */
final class Recusal extends Model
{
    use HasUuids;
    use UsesCentralConnection;

    protected $table = 'recusals';

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['staff_user_id', 'scope', 'scope_id', 'reason', 'created_by'];

    /**
     * The reason can name a relative ("the ward chair is my brother-in-law"),
     * which is somebody else's personal information held only so that a rule
     * can be enforced.
     *
     * @var list<string>
     */
    protected $hidden = ['reason'];

    protected function casts(): array
    {
        return [
            'scope' => RecusalScope::class,
            'reason' => 'encrypted',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class);
    }

    /**
     * Matches any of a subject's related ids at once, which is how a check
     * is actually asked: this report is in ward W, about person P, of party Y
     * — is this member of staff kept away from any of those?
     *
     * @param  Builder<$this>  $query
     * @param  array<string, list<string>>  $subjects  scope value => ids
     * @return Builder<$this>
     */
    public function scopeMatchingAny(Builder $query, array $subjects): Builder
    {
        return $query->where(function (Builder $query) use ($subjects): void {
            foreach ($subjects as $scope => $ids) {
                if ($ids === []) {
                    continue;
                }

                $query->orWhere(fn (Builder $q): Builder => $q
                    ->where('scope', $scope)
                    ->whereIn('scope_id', $ids));
            }

            /*
             * An empty subject list must match nothing. Without this the
             * nested where would be empty, which in SQL is every row — and a
             * recusal check that matches everything blocks all moderation.
             */
            $query->orWhereRaw('false');
        });
    }
}
