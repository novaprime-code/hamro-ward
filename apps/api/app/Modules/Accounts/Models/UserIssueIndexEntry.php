<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Issues\Enums\IssueLanguage;
use App\Modules\Issues\Enums\LifecycleStatus;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Tenancy\Models\Concerns\UsesCentralConnection;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One report of one citizen's, as central knows about it (docs/12 §14).
 *
 * A cache of a row in a municipality's `issues` table, written only by the
 * outbox drain and by `hw:issues:reindex`. Nothing is authorised from here:
 * see the migration.
 *
 * No `HasUuids`, and no `id`: the key is (tenant_id, issue_id), which Eloquent
 * cannot express, so every write goes through upsert() or a keyed update and
 * `$incrementing` is off to stop Eloquent inventing a key of its own.
 *
 * @property string $tenant_id
 * @property string $issue_id
 * @property string $user_id
 * @property string $public_id
 * @property string $ward_id
 * @property string $title
 * @property IssueLanguage $language
 * @property ModerationState $moderation_state
 * @property LifecycleStatus $lifecycle_status
 * @property Carbon $submitted_at
 * @property Carbon $updated_at
 */
final class UserIssueIndexEntry extends Model
{
    use UsesCentralConnection;

    public $incrementing = false;

    /** Written from the tenant row, never stamped by Eloquent. */
    public $timestamps = false;

    protected $table = 'user_issue_index';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'language' => IssueLanguage::class,
            'moderation_state' => ModerationState::class,
            'lifecycle_status' => LifecycleStatus::class,
            'submitted_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<AdminUnit, $this> */
    public function ward(): BelongsTo
    {
        return $this->belongsTo(AdminUnit::class, 'ward_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
