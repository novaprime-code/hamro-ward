<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A platform default for a setting a municipality may override
 * (docs/12 §12.4). Central; the override lives in TenantSetting.
 *
 * A row here is an operator admin's deliberate change to how the whole
 * platform behaves, so `reason` is required by the column, not only by the
 * dialog that writes it.
 *
 * @property string $key
 * @property mixed $value
 * @property string $reason
 * @property string|null $updated_by
 * @property Carbon $updated_at
 */
final class PlatformSetting extends Model
{
    use UsesCentralConnection;

    public const CREATED_AT = null;

    protected $table = 'settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['key', 'value', 'reason', 'updated_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'json',
            'updated_at' => 'datetime',
        ];
    }
}
