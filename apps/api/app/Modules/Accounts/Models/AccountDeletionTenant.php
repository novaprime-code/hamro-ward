<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Tenancy\Models\Concerns\UsesCentralConnection;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One municipality's share of one account's deletion (docs/12 §15).
 *
 * The ledger of the outbox that runs central -> tenant, which is the
 * direction `outbox_events` does not. A row per (account, municipality),
 * stamped `completed_at` only once that municipality's database no longer
 * links the account to anything.
 *
 * No `HasUuids` and no `id`: the key is (user_id, tenant_id), which Eloquent
 * cannot express, so `$incrementing` is off to stop it inventing one. Every
 * write is a keyed update or an upsert.
 *
 * @property string $user_id
 * @property string $tenant_id
 * @property Carbon|null $completed_at
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AccountDeletionTenant extends Model
{
    use UsesCentralConnection;

    public $incrementing = false;

    protected $table = 'account_deletion_tenants';

    protected $guarded = [];

    /**
     * The municipalities this account still has to be erased from, oldest
     * request first.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereNull('completed_at')->orderBy('created_at');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    protected function casts(): array
    {
        return [
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }
}
