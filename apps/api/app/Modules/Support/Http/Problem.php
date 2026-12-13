<?php

declare(strict_types=1);

namespace App\Modules\Support\Http;

use Illuminate\Http\JsonResponse;

/**
 * An API error as RFC 9457 problem+json.
 *
 * The format the API is specified to use for errors (docs/06 §16). This is
 * the first place that needs it — a refused submission has to say *which*
 * refusal it is, and "Unauthenticated." in a `message` key cannot carry
 * that — so what exists here is the builder plus the renderers for the
 * exceptions the submission endpoints raise. Sweeping the rest of the API's
 * errors into it is its own task.
 *
 * `type` is a relative URI reference, resolved by a client against the
 * request URL, and is the one member a caller should branch on: the status is
 * shared (403 covers several refusals) and the text is for a person.
 *
 * `message` duplicates `detail` as an extension member. RFC 9457 allows
 * extensions, and the web tier already reads `message` from every other error
 * this API returns (apps/web/src/lib/fortify.ts): without it, a refusal that
 * says exactly what went wrong would reach the citizen as a generic fallback.
 *
 * @phpstan-type ProblemExtensions array<string, mixed>
 */
final class Problem
{
    /**
     * @param  array<string, mixed>  $extensions  Extra members, e.g. retry_after
     * @param  array<string, string>  $headers
     */
    public static function response(
        string $type,
        string $title,
        int $status,
        string $detail,
        array $extensions = [],
        array $headers = [],
    ): JsonResponse {
        return response()->json([
            'type' => "/problems/{$type}",
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'message' => $detail,
            ...$extensions,
        ], $status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store',
            ...$headers,
        ]);
    }
}
