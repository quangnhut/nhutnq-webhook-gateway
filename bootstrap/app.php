<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Http\Middleware\SetApiTeam;
use App\Http\Middleware\SetTeamUrlDefaults;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        then: function () {
            Route::get('/up', HealthController::class)->name('health');
            Route::group([], base_path('routes/ingest.php'));
            Route::group([], base_path('routes/dev.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            SetTeamUrlDefaults::class,
        ]);

        // Set the current team before route models are resolved, so they are scoped to it.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureTeamMembership::class);
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetApiTeam::class);

        $middleware->alias(['abilities' => CheckAbilities::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Do not name the model, or echo the id, of a record that is missing or belongs to another team.
        $exceptions->render(fn (NotFoundHttpException $exception, Request $request) => $request->is('api/*')
            ? response()->json(['message' => 'Not found.'], 404)
            : null);
    })->create();
