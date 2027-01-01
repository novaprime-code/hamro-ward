<?php

declare(strict_types=1);

namespace App\Modules\Corrections\Support;

use App\Modules\Geography\Enums\AdminLevel;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssuePublicId;
use App\Modules\Offices\Models\Person;
use App\Modules\Tenancy\Models\Tenant;

/**
 * Which record a correction is about, worked out from the page it came from
 * (docs/05 §8.3: "resolved from the page when possible").
 *
 * **Resolved here and never taken from the submitter.** A `subject_id` a
 * stranger could choose would point a moderator at an unrelated record, and a
 * moderator who opens a correction expects the thing in front of them to be
 * the thing the correction is about. The page URL is the only input, it is
 * matched against routes this application owns, and anything that does not
 * match resolves to nothing — `page_url` is recorded either way and is what a
 * moderator actually opens.
 *
 * Two shapes resolve today, and they are the two whose record lives in the
 * municipality's own database:
 *
 *   /{locale}/issue/{code}                              a report
 *   /{locale}/ward/{province}/{district}/{level}/{n}    a ward
 *
 * A person, a party or a source page resolves to nothing on purpose rather
 * than by omission: those records are central (docs/12 §13), and a central
 * uuid in a tenant column that a moderator's screen will try to open in the
 * tenant is worse than no id at all. They are a correction about a page, and
 * the URL says which page.
 */
final class CorrectionSubject
{
    /** What a resolved subject is: the morph key and the row's id. */
    public const ISSUE = 'issue';

    public const WARD = 'admin_unit';

    public const PERSON = 'person';

    /**
     * @param  string  $municipalityPath  "{province}/{district}/{localLevel}"
     *                                    as the request's own route named it — the municipality ResolveTenant
     *                                    has already opened. A page URL naming a different one resolves to
     *                                    nothing: the record would be in another municipality's database, and
     *                                    looking for it there is what docs/12 §4.4 forbids.
     * @return array{0: ?string, 1: ?string} the morph key and id, or two nulls
     */
    public function resolve(Tenant $tenant, string $pageUrl, string $municipalityPath): array
    {
        $segments = $this->segments($pageUrl);

        if ($segments === []) {
            return [null, null];
        }

        // [locale, kind, ...rest]
        $kind = $segments[1] ?? null;

        return match ($kind) {
            'issue' => $this->issue($tenant, $segments[2] ?? null),
            'ward' => $this->ward($segments, $municipalityPath),
            'person' => $this->person($segments, $municipalityPath),
            default => [null, null],
        };
    }

    /**
     * The path of a URL on this site, split, with the query and fragment
     * dropped.
     *
     * An absolute URL is accepted because that is what a browser has to hand,
     * and only its path is read: the host is not checked, because a
     * correction naming somebody else's site is a correction about nothing
     * this application can resolve, and will fall through to two nulls on its
     * own.
     *
     * @return list<string>
     */
    private function segments(string $pageUrl): array
    {
        $path = parse_url(trim($pageUrl), PHP_URL_PATH);

        if (! is_string($path)) {
            return [];
        }

        return array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== ''));
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function issue(Tenant $tenant, ?string $code): array
    {
        if ($code === null) {
            return [null, null];
        }

        $normalised = IssuePublicId::normalise($code);

        /*
         * The code's first four characters name a municipality. A code from
         * ANOTHER municipality resolves to nothing rather than to a lookup:
         * this correction is being written into this tenant's database, and
         * an id from a different one would name a row that does not exist
         * here — docs/12 §4.4 forbids going looking for it, and a moderator
         * following it would get a 404 they could not explain.
         */
        if ($normalised === null || ! str_starts_with($tenant->tenant_key, substr($normalised, 0, 4))) {
            return [null, null];
        }

        $issue = Issue::query()->where('public_id', $normalised)->first();

        return $issue === null ? [null, null] : [self::ISSUE, $issue->id];
    }

    /**
     * @param  list<string>  $segments
     * @return array{0: ?string, 1: ?string}
     */
    private function ward(array $segments, string $municipalityPath): array
    {
        // /{locale}/ward/{province}/{district}/{localLevel}/{ward}
        if (count($segments) < 6) {
            return [null, null];
        }

        [, , $province, $district, $localLevel, $ward] = $segments;

        if ("{$province}/{$district}/{$localLevel}" !== $municipalityPath) {
            return [null, null];
        }

        if (preg_match('/^\d{1,2}$/', $ward) !== 1) {
            return [null, null];
        }

        /*
         * Published only, the same rule the ward page itself applies
         * (PublishedWard): an unpublished ward has no page for a reader to
         * have found a mistake on, so a URL naming one did not come from
         * reading it.
         */
        $unit = TenantAdminUnit::query()
            ->publiclyVisible()
            ->where('level', AdminLevel::Ward->value)
            ->where('ward_number', (int) $ward)
            ->first();

        return $unit === null ? [null, null] : [self::WARD, $unit->id];
    }

    /**
     * /{locale}/person/{province}/{district}/{local_level}/{slug}
     *
     * @param  list<string>  $segments
     * @return array{0: string|null, 1: string|null}
     */
    private function person(array $segments, string $municipalityPath): array
    {
        if (count($segments) < 6) {
            return [null, null];
        }

        [, , $province, $district, $localLevel, $slug] = $segments;

        if ("{$province}/{$district}/{$localLevel}" !== $municipalityPath) {
            return [null, null];
        }

        $person = Person::query()->publiclyVisible()->where('slug', $slug)->first();

        return $person === null ? [null, null] : [self::PERSON, $person->id];
    }
}
