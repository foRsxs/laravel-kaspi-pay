<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\KaspiPayServiceProvider;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [KaspiPayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'kaspi-pay.dashboard.enabled' => false,
            'kaspi-pay.poll.enabled' => false,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
}
