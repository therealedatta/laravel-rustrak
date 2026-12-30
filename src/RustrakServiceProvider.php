<?php

namespace TheRealEdatta\Rustrak;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Ssr\SsrRenderFailed;
use Sentry\ClientBuilder;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Severity;
use Sentry\State\HubInterface;
use TheRealEdatta\Rustrak\Privacy\EnvelopeFilter;
use TheRealEdatta\Rustrak\Sentry\PrivateHttpClient;
use TheRealEdatta\Rustrak\Support\Warning;
use Throwable;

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

        if ($this->app->runningUnitTests()) {
            $this->callAfterResolving(Vite::class, function (Vite $vite) {
                // Read the setting at render time so a single test can opt in after boot.
                $vite->useScriptTagAttributes(fn () => [
                    'data-sentry-test-disabled' => config('rustrak.report_during_tests') !== true,
                ]);
            });
        }

        Event::listen(SsrRenderFailed::class, function (object $event): void {
            // Inertia dispatches this event before throwing when throw_on_error is enabled.
            if (! config('rustrak.report_ssr_failures') || config('inertia.ssr.throw_on_error')) {
                return;
            }

            if (! config('sentry.dsn') || ! $this->app->bound(HubInterface::class)) {
                return;
            }

            try {
                $message = "Inertia SSR failed [{$event->component()}]: {$event->error}";
                if ($event->sourceLocation) {
                    $message .= " at {$event->sourceLocation}";
                }

                $this->app->make(HubInterface::class)->captureMessage($message, Severity::error());
            } catch (Throwable) {
                Warning::DeliveryFailed->log();
            }
        });
    }
}
