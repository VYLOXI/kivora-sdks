<?php

namespace Kivora\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kivora\Laravel\KivoraServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [KivoraServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('kivora.api_key', 'kiv_live_test');
        $app['config']->set('kivora.base_url', 'https://kivora.test/v1');
    }

    /** Raw text of a shared fixture. */
    protected function fixture(string $name): string
    {
        $standalone = __DIR__.'/../fixtures/'.$name;

        return file_get_contents(is_file($standalone) ? $standalone : __DIR__.'/../../fixtures/'.$name);
    }

    /**
     * A fake HTTP response backed by a shared fixture.
     *
     * @param  array<string, string>  $headers
     */
    protected function reply(string $fixture, int $status = 200, array $headers = []): mixed
    {
        $type = str_ends_with($fixture, '.sse') ? 'text/event-stream' : 'application/json';

        return Http::response($this->fixture($fixture), $status, $headers + [
            'Content-Type' => $type, 'X-Kivora-Request-ID' => 'req_hdr',
            'X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '59', 'X-RateLimit-Reset' => '12',
        ]);
    }

    /**
     * @return list<Request>
     */
    protected function sent(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0])->values()->all();
    }
}
