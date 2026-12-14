<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Queries;

use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationQueue as Queue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\ModerationItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One page of a municipality's queue (`HW-E14-F01-T03`; FR-MOD-01, FR-MOD-05).
 *
 * The filters are the ones the requirement names — state, type, ward, age —
 * plus assignment, because a queue two people work without it is a queue they
 * both start at the top of.
 *
 * DEFAULT IS OPEN ITEMS ONLY. A moderator opening the queue wants the work,
 * not the archive, and a default that showed everything would put months of
 * decided reports in front of today's three. Asking for a decided state is
 * explicit.
 *
 * The order is priority first, then what is most overdue. `due_at` ascending
 * with nulls last is deliberate: an item with no target is not urgent, it is
 * unmeasured, and it must not sort above something that is actually late.
 */
final class ModerationQueue
{
    public const PAGE_SIZE = 25;

    /**
     * @param  array{
     *     queue?: Queue|null,
     *     subject_type?: ModerationSubject|null,
     *     states?: list<ModerationState>,
     *     ward_id?: string|null,
     *     assigned_to?: string|null,
     *     unassigned?: bool,
     *     restricted?: bool|null,
     *     overdue?: bool,
     * }  $filters
     * @return Collection<int, ModerationItem>
     */
    public function page(array $filters, int $limit = self::PAGE_SIZE, int $offset = 0): Collection
    {
        return $this->filtered($filters)
            ->orderByDesc('priority')
            ->orderByRaw('due_at ASC NULLS LAST')
            ->orderBy('created_at')
            ->limit($limit)
            ->offset($offset)
            ->get();
    }

    /**
     * What each item on a page is about, in one look (FR-MOD-01; 09 §6 asks a
     * row for its ward and category as well as its age).
     *
     * A row needs a headline, or the queue is twenty-five identical lines
     * saying "Reported issue". It cannot come from ModerationSubjectResource:
     * that fetches one subject with its category and its ward, and a page of
     * twenty-five would be seventy-five queries. This is the same information
     * for a whole page in three — the issues, their categories, the wards —
     * and only the few fields a row shows.
     *
     * Keyed by item id rather than by subject id, because two subject types
     * may one day share an id space and the row knows its own id.
     *
     * @param  Collection<int, ModerationItem>  $items
     * @return array<string, array{title: string, category: string|null, ward_number: int|null}>
     */
    public function previews(Collection $items): array
    {
        $issueIds = $items
            ->filter(fn (ModerationItem $item): bool => $item->subject_type === ModerationSubject::Issue)
            ->map(fn (ModerationItem $item): string => $item->subject_id)
            ->values()
            ->all();

        $issues = $issueIds === []
            ? []
            : Issue::query()->with('category')->whereIn('id', $issueIds)->get()->keyBy('id')->all();

        $wardIds = $items
            ->map(fn (ModerationItem $item): ?string => $item->ward_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $wards = $wardIds === []
            ? []
            : TenantAdminUnit::query()->whereIn('id', $wardIds)->get()->keyBy('id')->all();

        $previews = [];

        foreach ($items as $item) {
            $issue = $issues[$item->subject_id] ?? null;
            $ward = $item->ward_id === null ? null : ($wards[$item->ward_id] ?? null);

            $previews[$item->id] = [
                // A subject this deployment cannot read yet still gets a row,
                // and the row says what it is rather than nothing at all.
                'title' => $issue->title ?? $item->subject_type->value,
                'category' => $issue->category->label_ne ?? $issue->category->label_en ?? $issue?->category_key,
                'ward_number' => $ward?->getAttribute('ward_number'),
            ];
        }

        return $previews;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function count(array $filters): int
    {
        return $this->filtered($filters)->count();
    }

    /**
     * How the queue is doing, for the header of the screen (FR-MOD-05): how
     * much work is open, and how much of it is already late.
     *
     * Counted with the same filters as the page, so the numbers describe what
     * the moderator is looking at rather than the municipality as a whole.
     *
     * @param  array<string, mixed>  $filters
     * @return array{open: int, overdue: int, awaiting_confirmation: int}
     */
    public function summary(array $filters): array
    {
        $open = $this->filtered([...$filters, 'states' => $this->openStates()]);

        return [
            'open' => (clone $open)->count(),
            'overdue' => (clone $open)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            'awaiting_confirmation' => (clone $open)->whereHas(
                'decisions',
                // The newest decision being a proposal is what "waiting" means,
                // and a correlated subquery is the only honest way to ask it
                // of many rows at once.
                fn (Builder $query): Builder => $query
                    ->where('decision', 'request_second_approval')
                    ->whereRaw(
                        'created_at = (SELECT max(created_at) FROM moderation_decisions d
                                        WHERE d.moderation_item_id = moderation_items.id)',
                    ),
            )->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ModerationItem>
     */
    private function filtered(array $filters): Builder
    {
        $query = ModerationItem::query();

        $states = $filters['states'] ?? null;

        if (is_array($states) && $states !== []) {
            $query->whereIn('state', array_map(
                static fn (ModerationState $state): string => $state->value,
                $states,
            ));
        } else {
            $query->whereIn('state', $this->openStateValues());
        }

        if (($filters['queue'] ?? null) instanceof Queue) {
            $query->where('queue', $filters['queue']->value);
        }

        if (($filters['subject_type'] ?? null) instanceof ModerationSubject) {
            $query->where('subject_type', $filters['subject_type']->value);
        }

        if (is_string($filters['ward_id'] ?? null)) {
            $query->where('ward_id', $filters['ward_id']);
        }

        if (is_string($filters['assigned_to'] ?? null)) {
            $query->where('assigned_to', $filters['assigned_to']);
        }

        if (($filters['unassigned'] ?? false) === true) {
            $query->whereNull('assigned_to');
        }

        if (is_bool($filters['restricted'] ?? null)) {
            $query->where('is_restricted', $filters['restricted']);
        }

        if (($filters['overdue'] ?? false) === true) {
            $query->whereNotNull('due_at')->where('due_at', '<', now());
        }

        return $query;
    }

    /** @return list<ModerationState> */
    private function openStates(): array
    {
        return [ModerationState::Pending, ModerationState::NeedsReview, ModerationState::Flagged];
    }

    /** @return list<string> */
    private function openStateValues(): array
    {
        return array_map(static fn (ModerationState $state): string => $state->value, $this->openStates());
    }
}
