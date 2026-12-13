<?php

declare(strict_types=1);

namespace App\Modules\Staff\Enums;

/**
 * What a staff member may do in ONE municipality (docs/12 §11.5). Not a
 * hierarchy: a verifier is not also a moderator. Every role can read the
 * municipality's staff views.
 */
enum TenantRole: string
{
    case Moderator = 'moderator';
    case Verifier = 'verifier';
    case DataEditor = 'data_editor';
    case Viewer = 'viewer';

    /**
     * The two roles D-002 calls restricted: deciding what the public sees,
     * and deciding what is true about a named person or party (docs/01 §8.2
     * rule 3).
     *
     * Collecting documents, translating and checking a reported problem in
     * the field are open to everyone whatever they have declared, which is
     * why `data_editor` and `viewer` are not here.
     */
    public function isRestricted(): bool
    {
        return match ($this) {
            self::Moderator, self::Verifier => true,
            self::DataEditor, self::Viewer => false,
        };
    }
}
