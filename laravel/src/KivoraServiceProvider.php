<?php

namespace Kivora\Laravel;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Kivora\Laravel\Exceptions\MissingApiKeyException;
use Kivora\Laravel\Http\HttpTransport;
use Kivora\Laravel\Http\Transport;

class KivoraServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/kivora.php', 'kivora');

        $this->app->singleton(Transport::class, function ($app) {
            $c = $app['config']->get('kivora');
            if (empty($c['api_key'])) {
                throw new MissingApiKeyException;
            }

            // Resolve the HTTP client lazily so Http::fake() in your tests applies.
            return new HttpTransport(
                fn () => Http::getFacadeRoot(),
                $c['api_key'],
                $c['base_url'],
                (float) $c['timeout'],
                (int) $c['max_retries'],
                $c['project'] ?? null,
            );
        });

        $this->app->singleton(Kivora::class, function ($app) {
            $events = ($app['config']->get('kivora.events') && $app->bound(Dispatcher::class)) ? $app->make(Dispatcher::class) : null;

            return new Kivora($app->make(Transport::class), $events);
        });
        $this->app->alias(Kivora::class, 'kivora');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/kivora.php' => config_path('kivora.php')], 'kivora-config');
        }
    }
}
