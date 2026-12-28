<?php

declare(strict_types=1);

use App\Modules\Issues\Enums\ReportingScope;
use App\Modules\Support\Validation\FailedRules;
use Database\Seeders\IssueCategorySeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\SourceTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

uses(RefreshDatabase::class);

/**
 * The machine-readable half of a 422 (HW-E15-F03-T02).
 *
 * These assert the shape the browser reads to write a validation message in
 * the reader's language. The English in `errors` stays the fallback, so what
 * matters here is that `rules` names the rule, its arguments, and — for the
 * size rules, whose sentence differs by what is being measured — which kind
 * of value the field holds.
 */
/**
 * @param  array<string, mixed>  $data
 * @param  array<string, mixed>  $rules
 * @return array<string, list<array{rule: string, parameters: list<string>, type?: string}>>
 */
function failed(array $data, array $rules): array
{
    $validator = Validator::make($data, $rules);
    $validator->fails();

    return FailedRules::from($validator);
}

it('names a missing field and takes no arguments', function (): void {
    expect(failed(['title' => ''], ['title' => 'required']))
        ->toBe(['title' => [['rule' => 'required', 'parameters' => []]]]);
});

it('carries the bound of a length rule, and that it measures a string', function (): void {
    expect(failed(['title' => 'short'], ['title' => 'string|min:10']))
        ->toBe(['title' => [['rule' => 'min', 'parameters' => ['10'], 'type' => 'string']]]);
});

it('measures an integer field as a number, not a string', function (): void {
    /*
     * The distinction the browser needs: Laravel reads min:10 as "at least 10
     * characters" for a string and "at least 10" for a number, and a sentence
     * written from the wrong one is wrong in a way the reader can see.
     */
    expect(failed(['hours' => 2], ['hours' => 'integer|min:10']))
        ->toBe(['hours' => [['rule' => 'min', 'parameters' => ['10'], 'type' => 'numeric']]]);
});

it('measures an array field by its count', function (): void {
    expect(failed(['photos' => []], ['photos' => 'array|min:1']))
        ->toBe(['photos' => [['rule' => 'min', 'parameters' => ['1'], 'type' => 'array']]]);
});

it('defaults to a string when the field declares no kind', function (): void {
    // Laravel's own default, so that a sentence is written rather than skipped.
    expect(failed(['note' => 'ab'], ['note' => 'min:5']))
        ->toBe(['note' => [['rule' => 'min', 'parameters' => ['5'], 'type' => 'string']]]);
});

it('carries both bounds of a between rule', function (): void {
    expect(failed(['ward' => 99], ['ward' => 'integer|between:1,32']))
        ->toBe(['ward' => [['rule' => 'between', 'parameters' => ['1', '32'], 'type' => 'numeric']]]);
});

it('carries the permitted values of an in rule', function (): void {
    expect(failed(['scope' => 'my_ward_only'], ['scope' => 'in:ward,local_level']))
        ->toBe(['scope' => [['rule' => 'in', 'parameters' => ['ward', 'local_level']]]]);
});

it('reports every rule a field failed, not only the first', function (): void {
    $out = failed(['email' => 'nope'], ['email' => 'email|min:20']);

    expect(array_column($out['email'], 'rule'))->toBe(['email', 'min']);
});

it('reports every field that failed', function (): void {
    $out = failed(['a' => '', 'b' => ''], ['a' => 'required', 'b' => 'required']);

    expect(array_keys($out))->toBe(['a', 'b']);
});

it('renders a rule name in snake case, as its message key is written', function (): void {
    // Laravel reports the failed rule as StudlyCase; the browser keys its copy
    // on the same spelling the framework's own language files use.
    expect(failed(['at' => 'yesterday'], ['at' => 'date']))
        ->toBe(['at' => [['rule' => 'date', 'parameters' => []]]]);
});

it('keeps only the last segment of an object rule class name', function (): void {
    /*
     * Rule::enum and friends are reported by their fully qualified class
     * name. Left alone, the browser would be keying copy on
     * `illuminate\validation\rules\enum`, which names a namespace rather
     * than a rule — and a rule written in app/Rules would key on a path.
     */
    $out = failed(['scope' => 'my_ward_only'], ['scope' => Rule::enum(ReportingScope::class)]);

    expect($out['scope'])->toBe([['rule' => 'enum', 'parameters' => []]]);
});

it('is empty when nothing failed', function (): void {
    expect(failed(['title' => 'long enough to pass'], ['title' => 'string|min:10']))->toBe([]);
});

// -- over HTTP ---------------------------------------------------------------

it('reaches the browser on a real refused request, alongside the English', function (): void {
    /*
     * End to end, because the extractor being right is not the same as the
     * renderer being reached: a 422 raised inside the framework has to pass
     * through the handler registered in bootstrap/app.php, and only requests
     * under api/v1 are rewritten.
     */
    $this->seed(SourceTypeSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(IssueCategorySeeder::class);

    withAdminHost();

    $response = asStaff(operatorAdmin(), 'PUT', '/staff/settings/issues.reporting_scope', [
        'value' => 'my_ward_only',
        'reason' => 'Brigading from outside the ward this week.',
        'confirm' => true,
    ])->assertStatus(422);

    // Laravel's English is still there, and is still the fallback.
    $response->assertJsonValidationErrors('value');

    /*
     * `enum`, not `in`: this endpoint validates against a backed enum, and an
     * object rule is reported by its class name. Only the last segment is
     * kept — a client should not have to know which namespace a rule was
     * written in to say something about it.
     */
    expect($response->json('rules.value'))->toBe([['rule' => 'enum', 'parameters' => []]]);
});
