<?php

declare(strict_types=1);

namespace App\Modules\Issues\Models;

use App\Modules\Issues\Enums\FlagReason;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "This should not be here" (docs/05 §6.5, FR-ISS-13).
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $moderation_item_id
 * @property FlagReason $reason
 * @property string|null $details
 * @property string $client_fingerprint
 * @property ModerationState $state
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class ContentFlag extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    /** The only content a citizen writes that the public can read today. */
    public const SUBJECT_ISSUE = 'issue';

    protected $table = 'content_flags';

    protected $guarded = [];

    protected $hidden = ['client_fingerprint'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reason' => FlagReason::class,
            'state' => ModerationState::class,
        ];
    }
}
