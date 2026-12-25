<?php

namespace App\Http\Middleware;

use App\Models\PersonalAccessToken;
use App\Support\CurrentTeam;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Make the API token's team the current team, so every query and policy is scoped to it. A token whose user has
 * left the team no longer authenticates.
 */
class SetApiTeam
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || ! $user->belongsToTeam($token->team)) {
            throw new AuthenticationException;
        }

        app(CurrentTeam::class)->set($token->team);

        return $next($request);
    }
}
