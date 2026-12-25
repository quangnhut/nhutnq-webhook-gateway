<?php

namespace App\Providers;

use App\Http\Middleware\EnsureTeamMembership;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Payloads\MongoPayloadStore;
use App\Payloads\PayloadStore;
use App\Payloads\PostgresPayloadStore;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PayloadStore::class, fn (Application $app) => match (config('gateway.payload_store')) {
            'mongo' => $app->make(MongoPayloadStore::class),
            default => $app->make(PostgresPayloadStore::class),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureTeamMiddleware();
        $this->configureRateLimiting();

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Replaces Pulse's own gate, which only opens Pulse in local. Matches Horizon's.
        Gate::define('viewPulse', fn (?User $user = null) => app()->isLocal()
            || in_array($user?->email, config('gateway.admin_emails'), true));
    }

    /**
     * Limit ingest requests per ingest token, so unknown tokens are limited too, and API requests per API token.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('ingest', fn (Request $request) => Limit::perSecond(config('gateway.ingest_rate_limit_per_second'))
            ->by((string) $request->route('token'))
            ->response(fn () => response()->json(['message' => 'Too many requests.'], 429)));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(config('gateway.api_rate_limit_per_minute'))
            ->by('token:'.($request->user()?->currentAccessToken()?->getKey() ?? $request->ip()))
            ->response(fn (Request $request, array $headers) => response()->json(['message' => 'Too many requests.'], 429, $headers)));
    }

    /**
     * Re-check team membership, and set the current team, on Livewire requests from team pages.
     */
    protected function configureTeamMiddleware(): void
    {
        Livewire::addPersistentMiddleware([
            EnsureTeamMembership::class,
        ]);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
