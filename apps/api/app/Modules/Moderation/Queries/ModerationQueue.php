<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Queries;

use App\Modules\Corrections\Models\Correction;
use App\Modules\Geography\Models\TenantAdminUnit;
use App\Modules\Issues\Enums\ModerationState;
use App\Modules\Issues\Models\ContentFlag;
use App\Modules\Issues\Models\Issue;
use App\Modules\Moderation\Enums\ModerationQueue as Queue;
use App\Modules\Moderation\Enums\ModerationSubject;
use App\Modules\Moderation\Models\IssueAppeal;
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

    /** Characters of a correction's message that a queue row shows. */
    private const HEADLINE_LENGTH = 80;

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
     * @return array<string, array{title: string, category: string|null, ward_number: int|null, appealed: bool}>
     */
    public function previews(Collection $items): array
    {
        $issueIds = $items
            ->filter(fn (ModerationItem $item): bool => $item->subject_type === ModerationSubject::Issue)
            ->map(fn (ModerationItem $item): string => $item->subject_id)
            ->values()
            ->all();

        /*
         * A flag's row is headed by the report it is about: "somebody
         * objected" is the queue's name, and which report is what tells one
         * row from the next.
         */
        $flagged = ContentFlag::query()
            ->whereIn('id', $items
                ->filter(fn (ModerationItem $item): bool => $item->subject_type === ModerationSubject::ContentFlag)
                ->pluck('subject_id'))
            ->pluck('subject_id', 'id')
            ->all();

        $issueIds = array_values(array_unique([...$issueIds, ...array_values($flagged)]));

        $issues = $issueIds === []
            ? []
            : Issue::query()->with('category')->whereIn('id', $issueIds)->get()->keyBy('id')->all();

        $correctionIds = $items
            ->filter(fn (ModerationItem $item): bool => $item->subject_type === ModerationSubject::Correction)
            ->map(fn (ModerationItem $item): string => $item->subject_id)
            ->values()
            ->all();

        /*
         * Only the two columns a row shows. A correction's message runs to
         * 2,000 characters and twenty-five of them is a megabyte of text to
         * draw one line each from.
         */
        $corrections = $correctionIds === []
            ? []
            : Correction::query()
                ->select(['id', 'message', 'page_url'])
                ->whereIn('id', $correctionIds)
                ->get()
                ->keyBy('id')
                ->all();

        $wardIds = $items
            ->map(fn (ModerationItem $item): ?string => $item->ward_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $wards = $wardIds === []
            ? []
            : TenantAdminUnit::query()->whereIn('id', $wardIds)->get()->keyBy('id')->all();

        $appealed = IssueAppeal::query()
            ->whereIn('moderation_item_id', $items->pluck('id'))
            ->pluck('moderation_item_id')
            ->all();

        $previews = [];

        foreach ($items as $item) {
            $issue = $issues[$flagged[$item->subject_id] ?? $item->subject_id] ?? null;
            $correction = $corrections[$item->subject_id] ?? null;
            $ward = $item->ward_id === null ? null : ($wards[$item->ward_id] ?? null);

            $previews[$item->id] = [
                // A subject this deployment cannot read yet still gets a row,
                // and the row says what it is rather than nothing at all.
                'title' => $issue->title
                    ?? ($correction === null ? null : self::headline($correction->message))
                    ?? $item->subject_type->value,
                /*
                 * A correction has no category, so the column carries the
                 * page it is about instead: that is the one thing that tells
                 * two corrections apart at a glance, and the column is headed
                 * by the subject type in any case.
                 */
                'category' => $issue->category->label_ne
                    ?? $issue->category->label_en
                    ?? $issue->category_key
                    ?? $correction?->page_url,
                'ward_number' => $ward?->getAttribute('ward_number'),
                'appealed' => in_array($item->id, $appealed, true),
            ];
        }

        return $previews;
    }

    /**
     * One line of a correction, for a queue row.
     *
     * Cut on a word where there is one to cut on, because a correction's
     * first eighty characters are a sentence a moderator is reading, not a
     * title somebody wrote to be truncated. Counted in characters rather
     * than bytes: a Devanagari message cut at eighty bytes is twenty-six
     * characters and a broken one at that.
     */
    private static function headline(string $message): string
    {
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? $message);

        if (mb_strlen($message) <= self::HEADLINE_LENGTH) {
            return $message;
        }

        $cut = mb_substr($message, 0, self::HEADLINE_LENGTH);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false || $space < self::HEADLINE_LENGTH - 20 ? $cut : mb_substr($cut, 0, $space)).'…';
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
