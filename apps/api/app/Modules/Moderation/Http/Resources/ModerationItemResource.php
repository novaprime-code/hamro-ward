<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Http\Resources;

use App\Modules\Moderation\Models\ModerationDecision;
use App\Modules\Moderation\Models\ModerationItem;

/**
 * An item of moderation work, as the queue and the review screen read it
 * (`HW-E14-F01-T03`; FR-MOD-01, FR-MOD-02, FR-MOD-05).
 *
 * Two shapes, because the two screens need different things and sending the
 * larger one to a list of twenty-five items would mean twenty-five subject
 * lookups and twenty-five decision histories for a page nobody has clicked
 * into yet.
 *
 * `waiting_for` and `overdue_by` are computed here rather than left to the
 * client. FR-MOD-05 asks the queue to show time since submission against the
 * target, and a client that works that out from two timestamps gets it wrong
 * in a different timezone — which is the timezone every one of these
 * moderators is in.
 */
final class ModerationItemResource
{
    /**
     * A row in the queue.
     *
     * `$preview` is the headline the queue screen puts on the row — the
     * title, category and ward of whatever the item is about. It is passed in
     * rather than looked up here because a page of rows must not cost a query
     * each; ModerationQueue::previews() reads a whole page at once.
     *
     * @param  array{title: string, category: string|null, ward_number: int|null, appealed: bool}|null  $preview
     * @return array<string, mixed>
     */
    public static function row(ModerationItem $item, ?array $preview = null): array
    {
        return [
            'id' => $item->id,
            'queue' => $item->queue->value,
            'subject_type' => $item->subject_type->value,
            'subject_id' => $item->subject_id,
            'state' => $item->state->value,
            'is_restricted' => $item->is_restricted,
            'ward_id' => $item->ward_id,
            'priority' => $item->priority,
            'assigned_to' => $item->assigned_to,
            'created_at' => $item->created_at?->toIso8601String(),
            'due_at' => $item->due_at?->toIso8601String(),
            'overdue' => $item->isOverdue(),
            ...self::timing($item),
            'title' => $preview['title'] ?? null,
            'category' => $preview['category'] ?? null,
            'ward_number' => $preview['ward_number'] ?? null,
            'appealed' => $preview['appealed'] ?? false,
        ];
    }

    /**
     * One item, with everything the review screen needs: the content, the
     * whole decision history, and what this moderator may do.
     *
     * @param  array<string, mixed>  $authority
     * @param  list<string>  $available
     * @return array<string, mixed>
     */
    public static function detail(ModerationItem $item, array $authority, array $available): array
    {
        return [
            ...self::row($item),
            'subject' => ModerationSubjectResource::for($item),
            'decisions' => $item->decisions()
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(self::decision(...))
                ->all(),
            'authority' => $authority,
            'available_decisions' => $available,
        ];
    }

    /**
     * One decision, as it was recorded (FR-MOD-02).
     *
     * The note is included: unlike the audit trail, this IS where a
     * moderator's reasoning is meant to live, and the next moderator reading
     * the item is exactly who it was written for.
     *
     * @return array<string, mixed>
     */
    public static function decision(ModerationDecision $decision): array
    {
        return [
            'id' => $decision->id,
            'decision' => $decision->decision->value,
            'proposes' => $decision->proposes?->value,
            'reason_code' => $decision->reason_code?->value,
            'note' => $decision->note,
            'actor_staff_id' => $decision->actor_staff_id,
            'created_at' => $decision->created_at->toIso8601String(),
        ];
    }

    /**
     * How long this has been waiting, and how late it is, in whole minutes.
     *
     * Minutes rather than a formatted string: the screen says "4 hours" in
     * Nepali or English, and a number is the only form both can render.
     *
     * @return array{waiting_minutes: int, overdue_minutes: int|null}
     */
    private static function timing(ModerationItem $item): array
    {
        $waiting = $item->created_at === null ? 0 : (int) $item->created_at->diffInMinutes(now(), absolute: true);

        $overdue = $item->isOverdue() && $item->due_at !== null
            ? (int) $item->due_at->diffInMinutes(now(), absolute: true)
            : null;

        return ['waiting_minutes' => $waiting, 'overdue_minutes' => $overdue];
    }
}
