<?php

namespace App\Http\Controllers;

use App\Actions\Health\CheckHealth;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * 200 when every check passes, otherwise 503. Only the names and results of the checks are shown, never
     * why one failed: the endpoint is public, for uptime monitors and load balancers.
     */
    public function __invoke(CheckHealth $checkHealth): JsonResponse
    {
        $checks = $checkHealth->handle();
        $healthy = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $healthy ? 'ok' : 'failing',
            'checks' => array_map(fn (bool $passed) => $passed ? 'ok' : 'failing', $checks),
        ], $healthy ? 200 : 503);
    }
}
