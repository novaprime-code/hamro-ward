<?php

declare(strict_types=1);

namespace App\Modules\Support\Validation;

use Illuminate\Validation\Validator;

/**
 * The machine-readable half of a 422.
 *
 * Laravel's validation response carries one English sentence per failed
 * field. The browser cannot translate a sentence, and this API does not
 * translate it either: `06` §16 settles that error text stays in English and
 * the reader's language is the browser's job, because the locale lives in the
 * URL the browser served and reaches the API only as an `Accept-Language`
 * header that nothing here reads (`D-106`).
 *
 * So a 422 carries the same facts twice: `errors`, which is Laravel's English
 * and stays the fallback, and `rules`, which is what the field failed and with
 * which arguments. A browser holding copy for a rule writes the sentence in
 * the reader's language; one that does not falls back to the English, which
 * still says what is wrong.
 *
 * The `type` member exists because Laravel picks its own message by it: `min`
 * reads "at least 10 characters" for a string and "at least 10" for a number,
 * and the browser needs the same distinction to write the same sentence. It is
 * derived from the rules the field was validated against, not guessed from the
 * value, which may be absent or of the wrong type — that being the failure.
 *
 * Typed against the concrete validator rather than the contract: reading the
 * rules a field declared is how the kind is derived, and `getRules` is the
 * framework's, not the interface's. ValidationException hands over the
 * concrete one.
 */
final class FailedRules
{
    /**
     * Rules whose message varies by the kind of value being measured.
     */
    private const SIZED = ['min', 'max', 'between', 'size', 'gt', 'gte', 'lt', 'lte'];

    /**
     * In the order Laravel resolves them: the first that a field declares wins.
     */
    private const KINDS = ['array', 'file', 'image', 'numeric', 'integer', 'string'];

    /**
     * @return array<string, list<array{rule: string, parameters: list<string>, type?: string}>>
     */
    public static function from(Validator $validator): array
    {
        $out = [];

        foreach ($validator->failed() as $attribute => $rules) {
            $entries = [];

            foreach ($rules as $rule => $parameters) {
                $name = self::snake($rule);

                $entry = [
                    'rule' => $name,
                    'parameters' => array_values(array_map(strval(...), $parameters)),
                ];

                if (in_array($name, self::SIZED, true)) {
                    $entry['type'] = self::kindOf($validator, $attribute);
                }

                $entries[] = $entry;
            }

            $out[$attribute] = $entries;
        }

        return $out;
    }

    /**
     * Which of Laravel's size variants applies to this field.
     */
    private static function kindOf(Validator $validator, string $attribute): string
    {
        $declared = [];

        foreach ($validator->getRules()[$attribute] ?? [] as $rule) {
            if (is_string($rule)) {
                $declared[] = self::snake(explode(':', $rule)[0]);
            }
        }

        foreach (self::KINDS as $kind) {
            if (in_array($kind, $declared, true)) {
                // integer and image are not variants of their own: Laravel
                // measures an integer as a number and an image as a file.
                return match ($kind) {
                    'integer' => 'numeric',
                    'image' => 'file',
                    default => $kind,
                };
            }
        }

        // Laravel's own default when a field declares no kind.
        return 'string';
    }

    /**
     * The spelling the browser keys its copy on.
     *
     * Laravel reports a failed rule as StudlyCase ("Min"), and an object rule
     * — Rule::enum, Password::defaults, anything in app/Rules — as its fully
     * qualified class name. The namespace is an implementation detail of
     * whoever wrote the rule, so only the last segment is kept: a client
     * should not have to know that `enum` lives in Illuminate\Validation\Rules
     * to write a sentence about it.
     */
    private static function snake(string $rule): string
    {
        $basename = substr(strrchr($rule, '\\') ?: '\\'.$rule, 1);

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $basename));
    }
}
