<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Models;

use App\Modules\Corrections\Support\CorrectionSubject;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Tenancy\Models\Concerns\UsesTenantConnection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "There is a mistake on this page" (docs/05 §8.3, FR-COR-02).
 *
 * Stored in the municipality the page is about, because the moderators who
 * can act on it are that municipality's (`D-094`).
 *
 * `reporter_contact` is encrypted and is only ever filled in by somebody with
 * no account: a signed-in correction already has an address central can
 * reach, and a second copy of one in a municipality's database buys nothing.
 * Nothing serialises this model to the public — a correction is not a public
 * record — so the encryption is about what a municipality's database holds at
 * rest rather than about what a response might leak.
 *
 * @property string $id
 * @property string $public_id
 * @property string $page_url
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string $message
 * @property string|null $suggested_source_url
 * @property string|null $reporter_user_id
 * @property string|null $reporter_contact
 * @property string $client_fingerprint
 * @property ModerationState $state
 * @property string|null $resolution_note
 * @property Carbon|null $reply_sent_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Correction extends Model
{
    use HasUuids;
    use UsesTenantConnection;

    protected $table = 'corrections';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ModerationState::class,
            'reporter_contact' => 'encrypted',
            'reply_sent_at' => 'datetime',
        ];
    }

    /**
     * Whether there is a page a public note could go on (FR-COR-03). Not a
     * report's page: those are a citizen's own words, which staff never edit.
     */
    public function canCarryANote(): bool
    {
        return in_array($this->subject_type, [CorrectionSubject::WARD, CorrectionSubject::PERSON], true);
    }
}
