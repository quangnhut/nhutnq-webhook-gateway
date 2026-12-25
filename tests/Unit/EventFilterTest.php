<?php

use App\Models\Event;
use App\Support\EventFilter;

/**
 * @param  array<string, mixed>|null  $filter
 * @param  array<string, array<int, string>>  $headers
 */
function filterMatches(?array $filter, string $body, array $headers = []): bool
{
    $event = new Event(['body' => $body, 'headers' => $headers]);

    return app(EventFilter::class)->matches($filter, $event);
}

function filterRule(string $path, string $op, mixed $value = null): array
{
    return ['all' => [['path' => $path, 'op' => $op, 'value' => $value]]];
}

$invoice = '{"type": "invoice.paid", "amount": 150, "data": {"customer": {"id": "cus_1"}}, "note": null}';

it('matches every event when there is no filter', function () {
    expect(filterMatches(null, 'not json'))->toBeTrue();
});

it('compares body values with each operator', function (array $filter, bool $expected) use ($invoice) {
    expect(filterMatches($filter, $invoice))->toBe($expected);
})->with([
    'eq matches' => [filterRule('body.type', 'eq', 'invoice.paid'), true],
    'eq differs' => [filterRule('body.type', 'eq', 'invoice.created'), false],
    'eq is strict about types' => [filterRule('body.amount', 'eq', '150'), false],
    'eq on a number' => [filterRule('body.amount', 'eq', 150), true],
    'eq on a nested path' => [filterRule('body.data.customer.id', 'eq', 'cus_1'), true],
    'neq differs' => [filterRule('body.type', 'neq', 'invoice.created'), true],
    'neq matches' => [filterRule('body.type', 'neq', 'invoice.paid'), false],
    'neq on a missing path' => [filterRule('body.missing', 'neq', 'x'), true],
    'in matches' => [filterRule('body.type', 'in', ['invoice.created', 'invoice.paid']), true],
    'in differs' => [filterRule('body.type', 'in', ['invoice.created']), false],
    'in with a value that is not a list' => [filterRule('body.type', 'in', 'invoice.paid'), false],
    'exists' => [filterRule('body.data.customer', 'exists'), true],
    'exists on a null value' => [filterRule('body.note', 'exists'), true],
    'exists on a missing path' => [filterRule('body.data.missing', 'exists'), false],
    'starts_with matches' => [filterRule('body.type', 'starts_with', 'invoice.'), true],
    'starts_with differs' => [filterRule('body.type', 'starts_with', 'charge.'), false],
    'starts_with on a number' => [filterRule('body.amount', 'starts_with', '1'), false],
    'eq on a missing path' => [filterRule('body.missing', 'eq', null), false],
    'an unknown operator' => [filterRule('body.type', 'contains', 'invoice'), false],
    'an unknown root' => [filterRule('query.type', 'eq', 'invoice.paid'), false],
]);

it('combines rules with all and any', function (array $filter, bool $expected) use ($invoice) {
    expect(filterMatches($filter, $invoice))->toBe($expected);
})->with([
    'all true' => [['all' => [
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'invoice.paid'],
        ['path' => 'body.amount', 'op' => 'eq', 'value' => 150],
    ]], true],
    'all with one false' => [['all' => [
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'invoice.paid'],
        ['path' => 'body.amount', 'op' => 'eq', 'value' => 1],
    ]], false],
    'any with one true' => [['any' => [
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'charge.failed'],
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'invoice.paid'],
    ]], true],
    'any all false' => [['any' => [
        ['path' => 'body.type', 'op' => 'eq', 'value' => 'charge.failed'],
    ]], false],
    'empty all' => [['all' => []], true],
    'empty any' => [['any' => []], false],
    'nested groups' => [['all' => [
        ['path' => 'body.amount', 'op' => 'exists'],
        ['any' => [
            ['path' => 'body.type', 'op' => 'eq', 'value' => 'charge.failed'],
            ['path' => 'body.type', 'op' => 'starts_with', 'value' => 'invoice.'],
        ]],
    ]], true],
]);

it('matches header names case-insensitively and any of their values', function () {
    $headers = ['x-env' => ['staging', 'prod']];

    expect(filterMatches(filterRule('headers.X-Env', 'eq', 'prod'), '{}', $headers))->toBeTrue()
        ->and(filterMatches(filterRule('headers.x-env', 'in', ['prod']), '{}', $headers))->toBeTrue()
        ->and(filterMatches(filterRule('headers.x-env', 'neq', 'prod'), '{}', $headers))->toBeFalse()
        ->and(filterMatches(filterRule('headers.x-env', 'neq', 'dev'), '{}', $headers))->toBeTrue()
        ->and(filterMatches(filterRule('headers.x-env', 'exists'), '{}', $headers))->toBeTrue()
        ->and(filterMatches(filterRule('headers.x-missing', 'exists'), '{}', $headers))->toBeFalse()
        ->and(filterMatches(filterRule('headers.x-missing', 'eq', 'prod'), '{}', $headers))->toBeFalse();
});

it('only matches header rules when the body is not JSON', function () {
    $headers = ['x-env' => ['prod']];

    expect(filterMatches(filterRule('headers.x-env', 'eq', 'prod'), 'type=invoice.paid', $headers))->toBeTrue()
        ->and(filterMatches(filterRule('body.type', 'exists'), 'type=invoice.paid', $headers))->toBeFalse()
        ->and(filterMatches(filterRule('body.type', 'neq', 'x'), 'type=invoice.paid', $headers))->toBeFalse()
        ->and(filterMatches(filterRule('body', 'exists'), '', $headers))->toBeFalse();
});

it('treats a JSON scalar body as having no fields', function () {
    expect(filterMatches(filterRule('body.type', 'exists'), '"invoice.paid"'))->toBeFalse()
        ->and(filterMatches(filterRule('body', 'eq', 'invoice.paid'), '"invoice.paid"'))->toBeTrue();
});
