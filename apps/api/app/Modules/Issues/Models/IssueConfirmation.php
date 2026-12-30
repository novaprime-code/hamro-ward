<?php

declare(strict_types=1);

namespace App\Modules\Issues\Models;

use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "I see this too" (docs/05 §6.5, FR-ISS-14). Read only as a count, which
 * `issues.confirmations_count` holds.
 *
 * @property string $id
 * @property string $issue_id
 * @property string $client_fingerprint
 * @property Carbon $created_at
 */
final class IssueConfirmation extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    public const UPDATED_AT = null;

    protected $table = 'issue_confirmations';

    protected $guarded = [];

    protected $hidden = ['client_fingerprint'];
}
