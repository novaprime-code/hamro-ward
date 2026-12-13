<?php

declare(strict_types=1);

namespace App\Modules\Geography\Support;

use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\TenantAdminUnit;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The ward a `/wards/{province}/{district}/{local_level}/{ward}` URL names,
 * inside the municipality ResolveTenant has already opened.
 *
 * One definition of "a ward you can address", shared by every endpoint under
 * that path, because the answer has to be the same on all of them: a ward
 * that is a 404 on the ward page must not be a ward a report can be filed
 * against, and two copies of this lookup are two chances for that to drift.
 *
 * UNPUBLISHED IS A 404, not an empty page. A ward still being checked is
 * indistinguishable from one that does not exist — the same choice
 * ResolveTenant makes for a municipality, and for the same reason: "exists
 * but hidden" leaks the onboarding queue.
 */
final class PublishedWard
{
    public static function numbered(int $wardNumber): TenantAdminUnit
    {
        $ward = TenantAdminUnit::query()
            ->publiclyVisible()
            ->where('level', AdminLevel::Ward->value)
            ->where('ward_number', $wardNumber)
            ->first();

        if ($ward === null) {
            throw new NotFoundHttpException("Ward {$wardNumber} is not published in this municipality.");
        }

        return $ward;
    }
}
