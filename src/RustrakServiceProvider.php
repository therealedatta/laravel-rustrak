<?php

namespace TheRealEdatta\Rustrak;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Sentry\ClientBuilder;
use Sentry\HttpClient\HttpClientInterface;
use TheRealEdatta\Rustrak\Privacy\EnvelopeFilter;
use TheRealEdatta\Rustrak\Sentry\PrivateHttpClient;

class RustrakServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rustrak.php', 'rustrak');

        if (interface_exists(HttpClientInterface::class) && method_exists(ClientBuilder::class, 'getHttpClient')) {
            $this->app->extend(ClientBuilder::class, function (ClientBuilder $builder, $app) {
                return $builder->setHttpClient(new PrivateHttpClient(
                    $builder->getHttpClient(),
                    $app->make(EnvelopeFilter::class),
                ));
            });
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/rustrak.php' => config_path('rustrak.php'),
        ], 'rustrak-config');

        RateLimiter::for('rustrak', function (Request $request) {
            $value = config('rustrak.requests_per_minute');
            $limit = filter_var(is_bool($value) ? null : $value, FILTER_VALIDATE_INT, [
                'options' => ['default' => 60, 'min_range' => 1],
            ]);

            return Limit::perMinute($limit)
                ->by(config('app.url').'|'.$request->ip())
                ->response(fn (Request $request, array $headers) => response('', 429, $headers));
        });

        $this->loadRoutesFrom(__DIR__.'/../routes/rustrak.php');
    }
}
