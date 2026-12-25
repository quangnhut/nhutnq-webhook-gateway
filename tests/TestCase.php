<?php

namespace Tests;

use App\Support\DnsResolver;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach the network: an HTTP call without a matching Http::fake() fails the test.
        Http::preventStrayRequests();
        $this->fakeDns();
    }

    /**
     * Answer DNS lookups without the network. Hosts not listed get a public address.
     *
     * @param  array<string, array<int, string>>  $hosts
     */
    protected function fakeDns(array $hosts = []): void
    {
        $this->app->instance(DnsResolver::class, new class($hosts) extends DnsResolver
        {
            /**
             * @param  array<string, array<int, string>>  $hosts
             */
            public function __construct(private array $hosts) {}

            public function addresses(string $host): array
            {
                return $this->hosts[$host] ?? ['93.184.215.14'];
            }
        });
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
