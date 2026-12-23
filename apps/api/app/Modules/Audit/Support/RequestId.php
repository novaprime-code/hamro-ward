<?php

declare(strict_types=1);

namespace App\Modules\Audit\Support;

use Illuminate\Support\Str;

/**
 * The correlation id of the request being served, for the audit trail
 * (docs/06 §19.2, "Repudiation": `audit_events` with request IDs).
 *
 * A singleton rather than something read off the request, because most audit
 * writes happen several layers below any controller — inside an action
 * inside a transaction — and threading a request through them to carry one
 * string would be a worse trade than this. The v0.2 security review
 * (HW-E01-F06-T01) found `request_id` null on all but two of the writes in
 * the application for exactly that reason: the column existed, and reaching
 * it from where the events are written did not.
 *
 * Null outside a request. A queued job and a console command have no request
 * to correlate with, and inventing one would make the column a liar: an
 * operator reading two events with different ids should be able to conclude
 * they came from different requests.
 */
final class RequestId
{
    private ?string $id = null;

    /** Starts a request's id. Called by AssignRequestId, once per request. */
    public function start(): string
    {
        return $this->id = (string) Str::uuid7();
    }

    public function get(): ?string
    {
        return $this->id;
    }
}
