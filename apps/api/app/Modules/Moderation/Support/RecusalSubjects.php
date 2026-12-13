<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Support;

use App\Modules\Moderation\Models\ModerationItem;
use App\Modules\Offices\Models\OfficeHolding;
use App\Modules\Staff\Enums\RecusalScope;

/**
 * Who and what a moderation item touches, in the vocabulary recusals are
 * written in (FR-MOD-03, D-002).
 *
 * A recusal says "not this party", "not this person", "not this ward". An
 * item says "a report in ward 4". Something has to join the two, and this is
 * it.
 *
 * THE JOIN IS DELIBERATELY WIDE. A report in ward 4 counts as touching every
 * person currently holding a seat in ward 4 and every party those seats were
 * won for, because what happens to a report about ward 4's drainage reflects
 * on whoever is responsible for ward 4's drainage — even though the report
 * names nobody, and reports are not supposed to name anybody (docs/03 §2).
 *
 * The cost is real: a moderator recused from one ward councillor cannot touch
 * that ward's queue at all. That is the intended direction. If it bites, the
 * answer is a narrower recusal — `person` rather than `party`, or none where
 * one was registered out of caution — and not a looser join here, because the
 * failure mode of a loose join is somebody moderating their own party's ward
 * while the system reports that everything was checked.
 */
final class RecusalSubjects
{
    /**
     * @return array<string, list<string>> recusal scope value => related ids
     */
    public function for(ModerationItem $item): array
    {
        if ($item->ward_id === null) {
            return [
                RecusalScope::AdminUnit->value => [],
                RecusalScope::Person->value => [],
                RecusalScope::Party->value => [],
            ];
        }

        /*
         * Seats held TODAY, not every seat ever held. A recusal is about a
         * present conflict of interest; a councillor who left office two
         * terms ago is history, and treating history as a conflict would
         * eventually recuse everybody from everything.
         */
        $holdings = OfficeHolding::query()
            ->where('constituency_id', $item->ward_id)
            ->whereDate('start_date', '<=', now())
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>', now()))
            ->get(['person_id', 'party_id']);

        return [
            RecusalScope::AdminUnit->value => [$item->ward_id],
            RecusalScope::Person->value => $holdings
                ->pluck('person_id')
                ->filter()
                ->unique()
                ->values()
                ->map(fn (mixed $id): string => (string) $id)
                ->all(),
            RecusalScope::Party->value => $holdings
                ->pluck('party_id')
                ->filter()
                ->unique()
                ->values()
                ->map(fn (mixed $id): string => (string) $id)
                ->all(),
        ];
    }
}
