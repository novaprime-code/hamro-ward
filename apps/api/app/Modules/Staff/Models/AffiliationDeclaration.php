<?php

declare(strict_types=1);

namespace App\Modules\Staff\Models;

use App\Modules\Tenancy\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one member of staff has declared about political affiliation
 * (docs/05 §9, docs/01 §8.2 rule 1, D-002).
 *
 * Readable only by an operator admin, and by the person it is about. Nothing
 * in the staff UI or any API response shows one person's declaration to
 * another, and `details` is encrypted at rest, so even an operator admin
 * reads it through this model rather than out of the database.
 *
 * @property string $id
 * @property string $staff_user_id
 * @property bool $has_affiliation
 * @property array<string, mixed>|null $details
 * @property Carbon $declared_at
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 */
final class AffiliationDeclaration extends Model
{
    use HasUuids;
    use UsesCentralConnection;

    protected $table = 'affiliation_declarations';

    /** @var list<string> */
    protected $fillable = [
        'staff_user_id',
        'has_affiliation',
        'details',
        'declared_at',
        'reviewed_by',
        'reviewed_at',
    ];

    /**
     * `details` is never serialised by accident. A declaration leaves this
     * application only through a response an operator admin asked for, built
     * field by field — not through toArray() on a model somebody happened to
     * have in hand.
     *
     * @var list<string>
     */
    protected $hidden = ['details'];

    protected function casts(): array
    {
        return [
            'has_affiliation' => 'boolean',
            // The column is text; this is what makes it ciphertext (and what
            // makes the array shape readable again on the way out).
            'details' => 'encrypted:array',
            'declared_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class);
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'reviewed_by');
    }

    public function isReviewed(): bool
    {
        return $this->reviewed_at !== null;
    }
}
