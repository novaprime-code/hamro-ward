<?php

declare(strict_types=1);

namespace App\Modules\Issues\Http\Controllers;

use App\Modules\Geography\Models\AdminUnit;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Geography\Support\LocalLevelPath;
use App\Modules\Issues\Models\TenantIssueCategory;
use App\Modules\Issues\Settings\IssueSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the report form needs before it can be drawn (`HW-E11-F02-T01`,
 * docs/09 §5.5).
 *
 * Three questions a citizen's browser cannot answer for itself, answered in
 * one request so the form does not flicker through three:
 *
 *  1. **May anyone report here at all?** The kill switch is a setting, not a
 *     build-time fact, and §5.5 says a paused municipality shows *no form* —
 *     which a client can only honour if it is told before it draws one.
 *     Reading it from a 503 on submit would mean a citizen writing a whole
 *     report and losing it.
 *  2. **About what?** The categories come from the municipality's OWN replica
 *     of the catalogue, in the same breath as the validation rule that will
 *     check them (IssueSubmissionController). A frontend holding its own copy
 *     of the fourteen would offer a category this municipality had
 *     deactivated, and the citizen would find out at step 4.
 *  3. **Whose problems are these?** The reporting scope and its cooldown
 *     (FR-ACC-09, §12.4). A municipality that accepts reports only about
 *     saved wards has to say so in step 1, before a citizen picks a ward they
 *     will not be allowed to report about — rule 5 of §12.4 is explicit that
 *     the restriction is shown before anybody starts writing.
 *
 *     The rule is sent, not the verdict: whether THIS citizen may report
 *     about THIS ward is a question about their saved wards, which the client
 *     already holds from `/api/v1/me/wards` with the date each was saved. The
 *     endpoint is unauthenticated, and answering a per-account question on it
 *     would mean either a per-citizen answer on a route with no session or a
 *     way to probe whether a given account has saved a given ward.
 *
 *  4. **Within what bounds?** The lengths §5.5 asks live counters to show.
 *     They are the database's CHECK constraints and the request rules; a third
 *     copy in TypeScript is a third thing to forget to change, and the one
 *     that would disagree is the one the citizen sees.
 *
 * Never cached: the pause is a live answer, and a cached "open" would keep a
 * form on screen after the operator pulled it.
 */
final class IssueFormController
{
    /**
     * The bounds, kept beside the rules they mirror.
     *
     * @var array<string, int>
     */
    private const LIMITS = [
        'title_min' => 5,
        'title_max' => 120,
        'description_min' => 10,
        'description_max' => 2000,
        'location_text_max' => 200,
    ];

    public function __invoke(Request $request, IssueSettings $settings): JsonResponse
    {
        $wardNumber = (int) $request->route('ward');

        $ward = TenantAdminUnit::query()
            ->publiclyVisible()
            ->where('level', 'ward')
            ->where('ward_number', $wardNumber)
            ->first();

        /*
         * The same 404 the ward page gives for a ward that is not published.
         * A citizen cannot report about a ward the municipality has not
         * published, and saying so here rather than at submit keeps the two
         * answers consistent.
         */
        if ($ward === null) {
            throw new NotFoundHttpException("Ward {$wardNumber} is not published in this municipality.");
        }

        $paused = $settings->submissionsPaused();
        $scope = $settings->reportingScope();

        /** @var AdminUnit $central */
        $central = $request->attributes->get('localLevel');

        return response()->json([
            'data' => [
                'ward' => [
                    'number' => $ward->ward_number,
                    'name' => ['ne' => $ward->name_ne, 'en' => $ward->name_en],
                    'slug_path' => $ward->slug_path,
                ],
                /*
                 * Named, not implied. §5.5 labels a ward "Permanent address ·
                 * Ward 4, Namuna Nagarpalika", and the review step has to
                 * repeat where the report is going. It also makes this
                 * response say which municipality answered it: ward 1 and a
                 * category list look the same everywhere, and a client that
                 * had somehow reached the wrong database could not have told
                 * (TenantIsolationTest asserts exactly this).
                 */
                'local_level' => [
                    'slug_path' => LocalLevelPath::of($central),
                    'name' => ['ne' => $central->name_ne, 'en' => $central->name_en],
                    'type' => $central->local_level_type?->value,
                ],
                'submissions_paused' => $paused,
                /*
                 * The municipality's rule, not this citizen's standing under
                 * it. `saved_ward_cooldown_hours` is sent whatever the scope
                 * is, so a client need not re-ask when the scope changes
                 * under it, and it is meaningless under `any_ward` anyway.
                 */
                'reporting' => [
                    'scope' => $scope->value,
                    'requires_saved_ward' => $scope->requiresSavedWard(),
                    'saved_ward_cooldown_hours' => $settings->savedWardCooldownHours(),
                ],
                // What the receipt is allowed to promise (09 §5.5), from the
                // same config the receipt copy reads.
                'review_hours' => $settings->reviewHours(),
                /*
                 * Empty while paused rather than absent: the shape stays the
                 * same, and there is nothing to choose from anyway.
                 */
                'categories' => $paused ? [] : TenantIssueCategory::query()
                    ->active()
                    ->orderBy('sort')
                    ->orderBy('key')
                    ->get()
                    ->map(fn (TenantIssueCategory $category): array => [
                        'key' => $category->key,
                        'label' => ['ne' => $category->label_ne, 'en' => $category->label_en],
                        'icon' => $category->icon,
                    ])
                    ->all(),
                'limits' => self::LIMITS,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
