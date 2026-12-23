<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Middleware;

use App\Modules\Audit\Support\RequestId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives each request an id, and says what it was (docs/06 §19.2).
 *
 * The id goes on every audit event the request writes and comes back in
 * `X-Request-Id`, so a citizen or a member of staff reporting that something
 * went wrong can quote one string and an operator can find every row it
 * touched.
 *
 * **The inbound header is ignored on purpose.** Echoing a caller's own
 * `X-Request-Id` would be friendlier to tracing, and would also let anybody
 * write chosen text into an append-only audit table and make two unrelated
 * requests look like one. The audit trail is the thing §19.2 lists this
 * under; a trail an outsider can season is not one. Cloudflare's ray id and
 * Caddy's access log both record the id below beside their own, which is
 * where cross-tier correlation belongs.
 */
final class AssignRequestId
{
    public function __construct(private readonly RequestId $requestId) {}

    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->requestId->start();

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Request-Id', $id);

        return $response;
    }
}
