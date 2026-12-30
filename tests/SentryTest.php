<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Ssr\SsrRenderFailed;
use RuntimeException;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Laravel\ServiceProvider;
use Sentry\Options;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use Sentry\UserDataBag;
use stdClass;

class SentryTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('rustrak.dsn', 'https://server@receiver.example.test/1');
    }

    public function test_the_route_exists_but_a_php_dsn_alone_does_not_enable_forwarding(): void
    {
        Http::fake();

        $this->assertTrue($this->app['router']->has('rustrak.tunnel'));
        $this->sendEnvelope()->assertNotFound()->assertContent('');

        Http::assertNothingSent();
    }

    public function test_forwarding_can_be_enabled_and_disabled_after_boot(): void
    {
        Http::fake();

        config()->set('rustrak.browser_dsn', true);
        $this->sendEnvelope()->assertOk();

        config()->set('rustrak.browser_dsn', false);
        $this->sendEnvelope()->assertNotFound();

        Http::assertSentCount(1);
    }

    private function client(): HttpClientInterface
    {
        $client = new class implements HttpClientInterface
        {
            public array $sent = [];

            public int $status = 202;

            public function sendRequest(Request $request, Options $options): Response
            {
                $this->sent[] = $request->getStringBody();

                return new Response($this->status, [], '');
            }
        };

        config()->set('sentry.dsn', config('rustrak.dsn'));
        config()->set('sentry.http_client', $client);
        config()->set('sentry.default_integrations', false);
        $this->app->register(ServiceProvider::class);

        return $client;
    }

    private function failSsr(?string $location = null): void
    {
        // Dispatch by name to exercise the listener without installing Inertia.
        $event = new class($location)
        {
            public array $page = ['url' => '/private-url', 'props' => ['name' => 'private-prop']];

            public string $error = 'Cannot render private@example.com';

            public string $stack = 'private-stack';

            public function __construct(public ?string $sourceLocation) {}

            public function component(): string
            {
                return 'Contacts/Show';
            }
        };

        $this->app['events']->dispatch(SsrRenderFailed::class, [$event]);
    }

    public function test_ssr_fallback_reports_one_filtered_php_error_without_page_data_or_a_browser_dsn(): void
    {
        config()->set('sentry.attach_stacktrace', true);
        config()->set('sentry.context_lines', 0);
        $http = $this->client();
        $this->failSsr('Contacts.tsx:12:8');

        $this->assertCount(1, $http->sent);
        $event = json_decode(explode("\n", $http->sent[0])[2], true);
        $this->assertSame('error', $event['level']);
        $this->assertSame('Inertia SSR failed [Contacts/Show]: Cannot render [email] at Contacts.tsx:12:8', $event['message']);
        $this->assertNotEmpty($event['stacktrace']['frames']);
        $this->assertStringNotContainsString('"vars"', $http->sent[0]);
        $this->assertDoesNotMatchRegularExpression('/private-(?:url|prop|stack)|private@example/', $http->sent[0]);
    }

    public function test_ssr_reports_without_a_location_can_be_disabled_independently_of_php_errors(): void
    {
        $http = $this->client();
        $this->failSsr();
        config()->set('rustrak.report_ssr_failures', false);
        $this->failSsr();
        $this->app->make(HubInterface::class)->captureMessage('Regular PHP error');

        $this->assertCount(2, $http->sent);
        $event = json_decode(explode("\n", $http->sent[0])[2], true);
        $this->assertSame('Inertia SSR failed [Contacts/Show]: Cannot render [email]', $event['message']);
        $this->assertStringContainsString('Regular PHP error', $http->sent[1]);
    }

    public function test_ssr_fallback_skips_a_missing_sdk_or_php_dsn_and_leaves_thrown_exceptions_to_laravel(): void
    {
        config()->set('sentry.dsn', config('rustrak.dsn'));
        $this->assertFalse($this->app->bound(HubInterface::class));
        $this->failSsr();

        $this->mock(HubInterface::class)->shouldNotReceive('captureMessage');
        config()->set('inertia.ssr.throw_on_error', true);
        $this->failSsr();

        config()->set('inertia.ssr.throw_on_error', false);
        config()->set('sentry.dsn', null);
        $this->failSsr();
    }

    public function test_a_reporting_failure_does_not_break_the_ssr_fallback(): void
    {
        config()->set('sentry.dsn', config('rustrak.dsn'));
        $this->mock(HubInterface::class)->shouldReceive('captureMessage')->once()->andThrow(new RuntimeException);
        Log::spy();

        $this->failSsr();

        Log::shouldHaveReceived('error')->once();
    }

    public function test_the_sdk_filters_serialized_errors_and_transactions_after_application_callbacks(): void
    {
        $http = $this->client();
        $called = false;
        config()->set('sentry.before_send', function (Event $event) use (&$called) {
            $called = true;

            return $event->setExtra(['user' => 'private contact']);
        });

        $sdk = $this->app->make(ClientBuilder::class)->getClient();
        $sdk->captureException(new RuntimeException('private@example.com'));

        $transaction = Event::createTransaction()
            ->setTransaction('GET /contacts/{id}')
            ->setStartTimestamp(microtime(true) - 0.1)
            ->setTimestamp(microtime(true));
        $sdk->captureEvent($transaction);

        $this->assertTrue($called);
        $this->assertCount(2, $http->sent);
        $this->assertStringNotContainsString('private@example.com', $http->sent[0]);
        $this->assertStringNotContainsString('private contact', $http->sent[0]);
        $this->assertStringContainsString('GET /contacts/{id}', $http->sent[1]);
        $this->assertStringContainsString('SentryTest.php', $http->sent[0]);
        $this->assertStringContainsString('RuntimeException', $http->sent[0]);
        $this->assertStringContainsString('"type":"transaction"', $http->sent[1]);
        $this->assertStringContainsString('"start_timestamp":', $http->sent[1]);
    }

    public function test_php_respects_application_callbacks_and_custom_filters(): void
    {
        $http = $this->client();
        config()->set('sentry.before_send', fn (Event $event) => $event->setMessage('application callback'));
        config()->set('rustrak.privacy_filter', 'app.filter');
        $this->app->bind('app.filter', fn () => fn (stdClass $item, string $type) => (object) ['message' => $item->message.' from '.$type]);

        $this->app->make(ClientBuilder::class)->getClient()->captureMessage('original');
        $this->assertCount(1, $http->sent);
        $this->assertStringContainsString('application callback from event', $http->sent[0]);
        $this->assertStringNotContainsString('original', $http->sent[0]);
    }

    public function test_check_ins_and_application_messages_survive_invalid_settings_without_a_browser_dsn(): void
    {
        $http = $this->client();
        config()->set('rustrak.privacy', 'hgih');
        $sdk = $this->app->make(ClientBuilder::class)->getClient();
        Log::spy();

        $sdk->captureMessage('Queue health check failed for private@example.org');
        $sdk->captureEvent(Event::createCheckIn()->setCheckIn(new CheckIn('daily-report', CheckInStatus::ok())));

        $this->assertCount(2, $http->sent);
        $this->assertStringContainsString('Queue health check failed for [email]', $http->sent[0]);
        $this->assertStringContainsString('"type":"check_in"', $http->sent[1]);
        $this->assertStringContainsString('"monitor_slug":"daily-report"', $http->sent[1]);
        $this->assertStringContainsString('"status":"ok"', $http->sent[1]);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_php_check_ins_still_reach_the_sdk_with_a_shared_project(): void
    {
        $http = $this->client();
        config()->set('rustrak.browser_dsn', true);
        $sdk = $this->app->make(ClientBuilder::class)->getClient();
        foreach ([true, false] as $privacy) {
            config()->set('rustrak.privacy', $privacy);
            $sdk->captureEvent(Event::createCheckIn()->setCheckIn(new CheckIn('nightly', CheckInStatus::ok())));
        }

        $this->assertCount(2, $http->sent);
        foreach ($http->sent as $body) {
            $this->assertStringContainsString('"type":"check_in"', $body);
            $this->assertStringContainsString('"monitor_slug":"nightly"', $body);
        }
    }

    public function test_php_transactions_are_not_subject_to_the_browser_size_limit(): void
    {
        $http = $this->client();
        $span = (new Span)->setOp('db.sql.query')
            ->setDescription('select * from users where id = ?')
            ->setData(['db.sql.bindings' => ['private'], 'example' => str_repeat('x', 1100)]);
        $span->finish();
        $transaction = Event::createTransaction()
            ->setTransaction('App\Jobs\SendDigest')
            ->setSpans(array_fill(0, 1000, $span))
            ->setStartTimestamp(microtime(true) - 0.1)
            ->setTimestamp(microtime(true));

        $this->app->make(ClientBuilder::class)->getClient()->captureEvent($transaction);

        $this->assertCount(1, $http->sent);
        $this->assertGreaterThan(1_048_576, strlen($http->sent[0]));
        $this->assertStringNotContainsString('private', $http->sent[0]);
        $this->assertCount(1000, json_decode(explode("\n", $http->sent[0])[2])->spans);
    }

    public function test_the_laravel_hub_filters_reports_with_an_explicit_user_id_and_automatic_pii_off(): void
    {
        config()->set('sentry.send_default_pii', false);
        $http = $this->client();
        $hub = $this->app->make(HubInterface::class);

        $hub->withScope(function (Scope $scope) use ($hub) {
            $scope->setUser(['id' => 42]);
            $hub->captureMessage('Contact private@example.test');
        });
        $hub->captureMessage('Guest');

        $this->assertCount(2, $http->sent);
        $event = json_decode(explode("\n", $http->sent[0])[2], true);
        $this->assertSame(['id' => '42'], $event['user']);
        $this->assertSame('Contact [email]', $event['message']);
        $this->assertArrayNotHasKey('user', json_decode(explode("\n", $http->sent[1])[2], true));
    }

    public function test_php_user_ids_are_countable_without_sending_other_user_details(): void
    {
        $http = $this->client();
        $sdk = $this->app->make(ClientBuilder::class)->getClient();
        foreach ([42, 'private@example.test'] as $id) {
            $user = UserDataBag::createFromArray(['id' => $id, 'email' => 'private@example.test', 'username' => 'private']);
            $sdk->captureEvent(Event::createEvent()->setMessage('test')->setUser($user));
        }

        $this->assertSame(['id' => '42'], json_decode(explode("\n", $http->sent[0])[2], true)['user']);
        $this->assertArrayNotHasKey('user', json_decode(explode("\n", $http->sent[1])[2], true));
    }

    public function test_a_lost_php_report_is_logged_once_without_reporting_itself_in_a_loop(): void
    {
        $http = $this->client();
        $sdk = $this->app->make(ClientBuilder::class)->getClient();
        // Simulates a log channel that also reports to the unavailable receiver.
        Log::shouldReceive('error')->once()->andReturnUsing(fn (string $message) => $sdk->captureMessage($message));

        $sdk->captureMessage('delivered');
        foreach ([0, 307, 503] as $status) {
            $http->status = $status;
            $sdk->captureMessage('lost');
        }

        $this->assertCount(5, $http->sent);
    }

    public function test_php_delivery_failures_are_logged_but_rate_limits_are_not(): void
    {
        $http = $this->client();
        $sdk = $this->app->make(ClientBuilder::class)->getClient();

        Log::spy();
        $failures = [0, 307, 401, 403, 404, 503];
        foreach ($failures as $index => $status) {
            $http->status = $status;
            $sdk->captureMessage('test');
            Log::shouldHaveReceived('error')->times($index + 1);
            $this->travel(61)->minutes();
        }

        foreach ([202, 400, 429] as $status) {
            $http->status = $status;
            $sdk->captureMessage('test');
        }
        Log::shouldHaveReceived('error')->times(count($failures));
    }

    public function test_the_php_adapter_does_not_send_on_failure_or_discard_and_respects_opt_out(): void
    {
        $http = $this->client();
        $client = $this->app->make(ClientBuilder::class)->getHttpClient();
        $request = new Request;
        $options = new Options;
        $request->setStringBody('unfiltered');

        Log::spy();
        $this->assertSame(400, $client->sendRequest($request, $options)->getStatusCode());

        $request->setStringBody("{}\n{\"type\":\"attachment\"}\nprivate");
        $this->assertSame(204, $client->sendRequest($request, $options)->getStatusCode());
        $this->assertSame([], $http->sent);

        config()->set('rustrak.privacy_filter', 'MissingFilter');
        $request->setStringBody("{}\n{\"type\":\"event\"}\n{\"message\":\"test\"}\n");
        $this->assertSame(400, $client->sendRequest($request, $options)->getStatusCode());
        $this->assertSame([], $http->sent);
        Log::shouldHaveReceived('warning')->once();

        config()->set('rustrak.privacy', false);
        $this->assertSame(202, $client->sendRequest($request, $options)->getStatusCode());
        $this->assertSame([$request->getStringBody()], $http->sent);
    }
}
