<?php

declare(strict_types=1);

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\Enums\ActorType;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\Support\RequestId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
| Every audit event a request writes can be traced back to that request
| (HW-E01-F06-T01; docs/06 §19.2, "Repudiation").
|
| The column has been on `audit_events` since v0.1 and two writes in the whole
| application were passing anything into it. The v0.2 security review added
| the middleware and the default; these are the assertions that say it is
| actually reaching the rows, which is the part that was missing before.
*/

uses(RefreshDatabase::class);

it('answers with the id it gave the request', function (): void {
    $response = $this->getJson('/api/v1/health');

    $id = $response->headers->get('X-Request-Id');

    expect($id)->not->toBeNull()
        // A person quoting this to an operator should be quoting something
        // that identifies one request and not one they could have guessed.
        ->and($id)->toMatch('/^[0-9a-f-]{36}$/');
});

it('gives two requests two different ids', function (): void {
    $first = $this->getJson('/api/v1/health')->headers->get('X-Request-Id');
    $second = $this->getJson('/api/v1/health')->headers->get('X-Request-Id');

    expect($first)->not->toBe($second);
});

it('ignores an id the caller asks for', function (): void {
    /*
     * The audit trail is append-only and is the record of who did what. A
     * caller who could choose the correlation id could make two unrelated
     * requests look like one, or write chosen text into a table nobody can
     * edit afterwards.
     */
    $response = $this->getJson('/api/v1/health', ['X-Request-Id' => 'chosen-by-the-caller']);

    expect($response->headers->get('X-Request-Id'))->not->toBe('chosen-by-the-caller');
});

it('stamps the serving request onto an audit event that names none', function (): void {
    $this->app->make(RequestId::class)->start();

    $event = $this->app->make(RecordAuditEvent::class)->central(
        actor: ActorType::System,
        action: 'test.event',
    );

    expect($event->request_id)->toBe($this->app->make(RequestId::class)->get())
        ->and(AuditEvent::query()->sole()->request_id)->not->toBeNull();
});

it('lets a caller with a better id of its own keep it', function (): void {
    /*
     * An import run passes its run id: the rows of one import belong
     * together, and that is more useful than the request that started it.
     *
     * A uuid, because the column is one — which is also why the id this
     * middleware generates is a uuid rather than something more readable.
     */
    $runId = (string) Str::uuid7();

    $this->app->make(RequestId::class)->start();

    $event = $this->app->make(RecordAuditEvent::class)->central(
        actor: ActorType::Importer,
        action: 'test.event',
        requestId: $runId,
    );

    expect($event->request_id)->toBe($runId);
});

it('leaves it null where there is no request', function (): void {
    /*
     * A queued job and a console command have no request to correlate with.
     * Null says so; an invented id would make an operator reading the trail
     * believe two unrelated runs were one.
     */
    $event = $this->app->make(RecordAuditEvent::class)->central(
        actor: ActorType::System,
        action: 'test.event',
    );

    expect($event->request_id)->toBeNull();
});
