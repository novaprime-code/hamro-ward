<?php

declare(strict_types=1);

namespace App\Modules\Staff\Support;

use Illuminate\Http\Request;

/**
 * Whether a request arrived on the staff host. The host comes from
 * Request::getHost(), which honours X-Forwarded-Host only from the proxies
 * named in security.trusted_proxies — the web tier's rewrite in front of
 * /api. Set anywhere else, the header is ignored and this answers on the
 * address the connection actually reached, which is what makes the admin
 * host a boundary rather than a request header a caller can choose.
 */
final class AdminHost
{
    public function matches(Request $request): bool
    {
        $configured = strtolower(trim((string) config('staff.admin_host')));

        return $configured !== '' && strtolower($request->getHost()) === $configured;
    }
}
