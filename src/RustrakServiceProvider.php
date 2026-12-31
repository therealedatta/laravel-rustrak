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
use Sentry\DataCollection\DataCollectionOptions;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\Event as SentryEvent;
use Sentry\EventHint;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\Laravel\Version;
use Sentry\Options;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Sentry\UserDataBag;
use TheRealEdatta\Rustrak\Privacy\EnvelopeFilter;
use TheRealEdatta\Rustrak\Privacy\Redactor;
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
                $this->configureSentry($builder->getOptions());

                return $builder->setHttpClient(new PrivateHttpClient(
                    $builder->getHttpClient(),
                    $app->make(EnvelopeFilter::class),
                ));
            });
        }
    }

    private function configureSentry(Options $options): void
    {
        if (config('rustrak.user_id') === true) {
            $beforeSend = $options->getBeforeSendCallback();
            $options->setBeforeSendCallback(static function (SentryEvent $event, ?EventHint $hint = null) use ($beforeSend) {
                self::attachUserId($event);

                return $beforeSend($event, $hint);
            });
        }

        $ignored = $options->getIgnoreTransactions();
        if (! in_array('/monitoring', $ignored, true)) {
            $options->setIgnoreTransactions([...$ignored, '/monitoring']);
        }

        if (config('rustrak.privacy') === false
            || ! method_exists($options, 'setDataCollection')
            || ! class_exists(Version::class)
            || version_compare(Version::SDK_VERSION, '4.29.0', '<')) {
            return;
        }

        // The resolved SDK options no longer distinguish omitted fields from explicit choices.
        $settings = config('sentry.data_collection');
        if ($settings !== null && ! is_array($settings)) {
            return;
        }

        // The new policy would override explicit legacy PII or re-enable disabled source context.
        if ($settings === null && ($options->shouldSendDefaultPii() || $options->getContextLines() === null)) {
            return;
        }

        $options->setDataCollection($this->dataCollection($settings ?? [], $options->getContextLines() ?? 0));
    }

    private static function attachUserId(SentryEvent $event): void
    {
        try {
            // Console workers also have a request, but only HTTP routes have a matched route.
            if ($event->getUser() !== null || request()->route() === null || ! auth()->hasResolvedGuards()) {
                return;
            }

            $guard = auth()->guard();
            if (! $guard->hasUser()) {
                return;
            }

            $id = Redactor::userId($guard->user()->getAuthIdentifier());
            if ($id !== null) {
                $event->setUser(UserDataBag::createFromUserIdentifier($id));
            }
        } catch (Throwable) {
            // Authentication failures must never prevent reporting the original error.
        }
    }

    private function dataCollection(array $settings, int $contextLines): DataCollectionOptions
    {
        $off = ['mode' => 'off'];
        $cookies = $settings['cookies'] ?? null;
        $query = $settings['url_query_params'] ?? null;
        $collection = new DataCollectionOptions([
            'user_info' => ($settings['user_info'] ?? false) === true,
            'cookies' => $cookies instanceof KeyValueCollectionBehavior ? $cookies : $off,
            'http_headers' => [
                'request' => ['mode' => 'allowList', 'terms' => ['User-Agent']],
                'response' => $off,
            ],
            'http_bodies' => [],
            'url_query_params' => $query instanceof KeyValueCollectionBehavior ? $query : $off,
            'gen_ai' => ['inputs' => false, 'outputs' => false],
            'database_query_data' => ($settings['database_query_data'] ?? false) === true,
            'queues' => ($settings['queues'] ?? false) === true,
            'stack_frame_variables' => false,
            'frame_context_lines' => $contextLines,
        ]);

        // The SDK setters keep the current value on invalid input. The constructor would
        // fall back to collecting cookies, request bodies and other sensitive fields.
        if (is_array($cookies) && $cookies !== []) {
            $collection->setCookies($cookies);
        }
        if (is_array($query) && $query !== []) {
            $collection->setUrlQueryParams($query);
        }
        // An empty rule means an unrestricted deny list to the SDK.
        $headers = $settings['http_headers'] ?? [];
        if (is_array($headers)) {
            $headers = array_filter($headers, static fn ($rule) => $rule !== []);
            if ($headers !== []) {
                $collection->setHttpHeaders($headers);
            }
        }
        if (is_array($settings['http_bodies'] ?? null)) {
            $collection->setHttpBodies($settings['http_bodies']);
        }
        if (is_array($settings['gen_ai'] ?? null)) {
            $collection->setGenAi($settings['gen_ai']);
        }
        if (is_int($settings['frame_context_lines'] ?? null)) {
            $collection->setFrameContextLines($settings['frame_context_lines']);
        }
        if (isset($settings['stack_frame_variables']) && $settings['stack_frame_variables'] !== []) {
            $collection->setStackFrameVariables($settings['stack_frame_variables']);
        }

        return $collection;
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
