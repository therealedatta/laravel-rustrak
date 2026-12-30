<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as BaseTestCase;
use TheRealEdatta\Rustrak\RustrakServiceProvider;

abstract class TestCase extends BaseTestCase
{
    protected const PATH = '/monitoring';

    protected const HEADER = '{"dsn":"https://public@app.example.test/1"}';

    protected const ENVELOPE = self::HEADER."\n{\"type\":\"event\"}\n{\"message\":\"test\"}\n";

    protected function getPackageProviders($app): array
    {
        return [RustrakServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://app.example.test');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('rustrak.dsn', 'http://server@receiver.example.test:9000/1');
        $app['config']->set('rustrak.browser_dsn', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function sendEnvelope(string $body = self::ENVELOPE, string $url = self::PATH, array $server = []): TestResponse
    {
        return $this->call('POST', $url, [], [], [], $server + ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'], $body);
    }
}
