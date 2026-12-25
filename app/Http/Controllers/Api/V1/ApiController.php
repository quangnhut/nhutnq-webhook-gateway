<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    /**
     * The page size asked for with ?per_page, between 1 and 100. Defaults to 25.
     */
    protected function perPage(Request $request): int
    {
        return max(1, min(100, $request->integer('per_page', 25)));
    }

    /**
     * Make every rule optional, for a PATCH that changes only the fields it sends.
     *
     * @param  array<string, array<int, mixed>>  $rules
     * @return array<string, array<int, mixed>>
     */
    protected function sometimes(array $rules): array
    {
        return array_map(fn (array $fieldRules) => ['sometimes', ...$fieldRules], $rules);
    }
}
