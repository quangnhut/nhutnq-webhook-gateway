<?php

use App\Enums\ApiAbility;
use App\Enums\DeliveryStatus;
use App\Enums\HttpMethod;
use App\Enums\SourceVerifier;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/**
 * The API routes as "METHOD /path" => the token ability they need, with paths as written in the spec.
 *
 * @return array<string, string|null>
 */
function apiRouteOperations(): array
{
    $operations = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $ability = collect($route->gatherMiddleware())
            ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'abilities:'))
            ->map(fn (string $middleware) => substr($middleware, strlen('abilities:')))
            ->first();

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operations[$method.' '.substr($route->uri(), strlen('api/v1'))] = $ability;
        }
    }

    ksort($operations);

    return $operations;
}

/**
 * The spec's operations as "METHOD /path" => their x-ability.
 *
 * @return array<string, string|null>
 */
function specOperations(): array
{
    $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
    $operations = [];

    foreach ($spec['paths'] as $path => $item) {
        foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
            if (isset($item[$method])) {
                $operations[strtoupper($method).' '.$path] = $item[$method]['x-ability'] ?? null;
            }
        }
    }

    ksort($operations);

    return $operations;
}

test('the OpenAPI spec describes every API route, and only those, with the ability each needs', function () {
    expect(specOperations())->toBe(apiRouteOperations());
});

test('every API route needs exactly one known ability', function () {
    expect(array_unique(array_values(apiRouteOperations())))
        ->each->toBeIn(array_column(ApiAbility::cases(), 'value'));
});

test('the spec\'s enums match the application\'s', function () {
    $schemas = Yaml::parseFile(base_path('docs/openapi.yaml'))['components']['schemas'];

    expect($schemas['DeliveryStatus']['enum'])->toBe(array_column(DeliveryStatus::cases(), 'value'))
        ->and($schemas['Verifier']['enum'])->toBe(array_column(SourceVerifier::cases(), 'value'))
        ->and($schemas['HttpMethod']['enum'])->toBe(array_column(HttpMethod::cases(), 'value'));
});

test('every reference in the spec points at a defined component', function () {
    $yaml = file_get_contents(base_path('docs/openapi.yaml'));
    $components = Yaml::parse($yaml)['components'];

    preg_match_all("~\\\$ref: '#/components/(\\w+)/(\\w+)'~", $yaml, $matches, PREG_SET_ORDER);

    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $section, $name]) {
        expect($components[$section] ?? [])->toHaveKey($name);
    }
});
