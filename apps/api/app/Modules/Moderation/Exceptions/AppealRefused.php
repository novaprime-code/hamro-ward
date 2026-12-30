<?php

declare(strict_types=1);

namespace App\Modules\Moderation\Exceptions;

use App\Modules\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** An appeal that cannot be made (FR-ISS-15). */
final class AppealRefused extends RuntimeException
{
    private function __construct(
        private readonly string $type,
        private readonly string $title,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    public static function alreadyMade(): self
    {
        return new self(
            type: 'already-appealed',
            title: 'Already appealed',
            detail: 'You have already appealed this decision. A report can be appealed once.',
        );
    }

    public static function notRefused(): self
    {
        return new self(
            type: 'nothing-to-appeal',
            title: 'Nothing to appeal',
            detail: 'This report has not been refused, so there is no decision to appeal.',
        );
    }

    public function render(Request $request): JsonResponse
    {
        return Problem::response(type: $this->type, title: $this->title, status: 409, detail: $this->getMessage());
    }
}
