<?php

declare(strict_types=1);

namespace App\Modules\Issues\Queries;

use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The reports the public may see (`HW-E11-F01-T03`; FR-ISS-05, FR-ISS-09).
 *
 * Every public read goes through here, and the `approved` filter is in ONE
 * place for that reason: a pending report is somebody's unreviewed accusation
 * about a named street, and the way it ends up in public is not a malicious
 * request but a second query written later that forgets the clause. There is
 * no method on this class that can return anything else.
 *
 * Coordinates are rounded in SQL rather than after loading, so the exact
 * point never enters PHP on a public path (FR-ISS-09) — not even into a
 * variable that a later `dd()` or a log line could spill.
 */
final class ApprovedIssues
{
    /**
     * One page of a ward's approved reports, newest first.
     *
     * The rows come back as Issue models, which is safe here precisely
     * because select() never asks for the reporter columns: there is nothing
     * on the model to leak, rather than something hidden that a later
     * `toArray()` might stop hiding.
     *
     * @return Collection<int, Issue>
     */
    public function forWard(string $wardId, int $limit, int $offset = 0): Collection
    {
        return $this->select()
            ->where('ward_id', $wardId)
            ->orderByDesc('published_at')
            ->orderByDesc('submitted_at')
            ->limit($limit)
            ->offset($offset)
            ->get();
    }

    public function countForWard(string $wardId): int
    {
        return $this->approved()->where('ward_id', $wardId)->count();
    }

    /**
     * One approved report of a ward, by its public id, or null. The ward is
     * part of the lookup, not a filter applied afterwards: the id is in a URL
     * that also names a ward, and a report answered under the wrong ward's
     * address would be a quiet lie about where the problem is.
     */
    public function one(string $wardId, string $publicId): ?Issue
    {
        return $this->select()
            ->with('photos')
            ->where('ward_id', $wardId)
            ->where('public_id', $publicId)
            ->first();
    }

    /**
     * One approved report anywhere in this municipality, by its public id.
     *
     * The ward is NOT part of the lookup here, and that is the difference
     * from one(): this answers a tracking code, which carries its
     * municipality in its first four characters but says nothing about a
     * ward. A citizen reading a code off a receipt — or over the phone to a
     * ward office — does not know which ward the office filed it under, and
     * should not have to.
     */
    public function byPublicId(string $publicId): ?Issue
    {
        return $this->select()
            ->with('photos')
            ->where('public_id', $publicId)
            ->first();
    }

    /**
     * @return Builder<Issue>
     */
    private function approved(): Builder
    {
        return Issue::query()->where('moderation_state', ModerationState::Approved->value);
    }

    /**
     * The public columns, with the location already reduced to what this
     * report's precision allows.
     *
     * The photographs are NOT loaded here. A ward page lists twenty reports
     * and shows none of them, so the two single-report lookups ask for
     * `photos` themselves and the list does not pay for a query it would
     * throw away.
     *
     * @return Builder<Issue>
     */
    private function select(): Builder
    {
        $decimals = (int) config('issues.approximate_decimals');

        return $this->approved()
            ->with('category')
            ->select([
                'id',
                'public_id',
                'ward_id',
                'category_key',
                'title',
                'description',
                'language',
                'location_public_precision',
                'location_text',
                'lifecycle_status',
                'confirmations_count',
                'submitted_at',
                'published_at',
            ])
            /*
             * `exact` returns the point as stored, because the reporter chose
             * to show it. `approximate` snaps to a grid of about 100 m — a
             * grid, not an offset, so that reading the same report twice
             * cannot average the noise away. `ward_only` returns nothing at
             * all, and does so in SQL: there is no row shape in which the
             * coordinate is present and the renderer is trusted to drop it.
             */
            ->selectRaw(
                "CASE location_public_precision
                    WHEN 'exact' THEN ST_Y(location::geometry)
                    WHEN 'approximate' THEN round(ST_Y(location::geometry)::numeric, ?)
                 END AS latitude",
                [$decimals],
            )
            ->selectRaw(
                "CASE location_public_precision
                    WHEN 'exact' THEN ST_X(location::geometry)
                    WHEN 'approximate' THEN round(ST_X(location::geometry)::numeric, ?)
                 END AS longitude",
                [$decimals],
            );
    }
}
