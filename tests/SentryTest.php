<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Ssr\SsrRenderFailed;
use RuntimeException;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Laravel\ServiceProvider;
use Sentry\Laravel\Tracing\ServiceProvider as TracingServiceProvider;
use Sentry\Laravel\Version;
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

    public function test_the_tunnel_skips_only_its_transaction_and_keeps_the_sdk_exclusions(): void
    {
        Http::fake();
        config(['rustrak.browser_dsn' => true, 'sentry.traces_sample_rate' => 1.0]);
        $http = $this->client();
        $this->app->register(TracingServiceProvider::class);
        $sdk = $this->app->make(HubInterface::class)->getClient();
        $ignored = config('sentry.ignore_transactions');
        $this->assertSame([...$ignored, self::PATH], $sdk->getOptions()->getIgnoreTransactions());

        $this->sendEnvelope()->assertOk();
        Http::assertSentCount(1);
        $this->assertSame([], $http->sent);

        $sdk->captureEvent(Event::createEvent()->setTransaction(self::PATH)->setMessage('Tunnel failure'));

        // The second request shares the test process and needs a fresh trace.
        $this->app->make(HubInterface::class)->setSpan(null);
        $this->app['router']->get('/monitoring/details', fn () => 'ok');
        $this->get('/monitoring/details')->assertOk();

        $this->assertCount(2, $http->sent);
        $this->assertStringContainsString('Tunnel failure', $http->sent[0]);
        $this->assertStringContainsString('/monitoring/details', $http->sent[1]);
    }

    public function test_tunnel_exclusion_is_independent_of_privacy_and_preserves_custom_rules(): void
    {
        config(['rustrak.privacy' => false, 'sentry.ignore_transactions' => ['/health', '/^\/debug/']]);
        $this->client();
        $options = $this->app->make(HubInterface::class)->getClient()->getOptions();

        $this->assertSame(['/health', '/^\/debug/', self::PATH], $options->getIgnoreTransactions());
        $this->assertSame(['/health', '/^\/debug/'], config('sentry.ignore_transactions'));
        if (method_exists($options, 'getDataCollection')) {
            $this->assertNull($options->getDataCollection());
        }

        config(['sentry.ignore_transactions' => ['/health', self::PATH]]);
        $this->assertSame(['/health', self::PATH], $this->app->make(ClientBuilder::class)->getOptions()->getIgnoreTransactions());
    }

    public function test_php_collection_defaults_are_private_before_redaction_on_supported_sdks(): void
    {
        config(['sentry.context_lines' => 2]);
        $this->client();
        $options = $this->app->make(HubInterface::class)->getClient()->getOptions();

        $this->assertNull(config('sentry.data_collection'));
        if (version_compare(Version::SDK_VERSION, '4.29.0', '<')) {
            if (method_exists($options, 'getDataCollection')) {
                $this->assertNull($options->getDataCollection());
            }

            return;
        }

        $collection = $options->getDataCollection();
        $this->assertNotNull($collection);
        $this->assertFalse($collection->shouldCollectUserInfo());
        $this->assertTrue($collection->getCookies()->isOff());
        $headers = $collection->getHttpHeaders();
        $this->assertSame('allowList', $headers['request']->getMode());
        $this->assertSame(['User-Agent'], $headers['request']->getTerms());
        $this->assertTrue($headers['response']->isOff());
        $this->assertSame([], $collection->getHttpBodies());
        $this->assertTrue($collection->getUrlQueryParams()->isOff());
        $this->assertSame(['inputs' => false, 'outputs' => false], $collection->getGenAi());
        $this->assertFalse($collection->shouldCollectDatabaseQueryData());
        $this->assertFalse($collection->shouldCollectQueues());
        $this->assertTrue($collection->getStackFrameVariables()->isOff());
        $this->assertSame(2, $collection->getFrameContextLines());
    }

    private function requireDataCollection(): void
    {
        if (version_compare(Version::SDK_VERSION, '4.29.0', '<')) {
            $this->markTestSkipped('Data collection requires sentry-laravel 4.29.');
        }
    }

    public function test_partial_collection_overrides_keep_the_other_defaults_and_replace_lists(): void
    {
        $this->requireDataCollection();

        $overrides = [
            'user_info' => true,
            'http_headers' => ['request' => ['mode' => 'allowList', 'terms' => []]],
            'gen_ai' => ['inputs' => true],
            'frame_context_lines' => 0,
        ];
        config(['sentry.data_collection' => $overrides, 'rustrak.privacy_filter' => 'app.filter']);
        $this->client();
        $collection = $this->app->make(HubInterface::class)->getClient()->getOptions()->getDataCollection();

        $this->assertTrue($collection->shouldCollectUserInfo());
        $this->assertSame([], $collection->getHttpHeaders()['request']->getTerms());
        $this->assertTrue($collection->getHttpHeaders()['response']->isOff());
        $this->assertSame(['inputs' => true, 'outputs' => false], $collection->getGenAi());
        $this->assertSame(0, $collection->getFrameContextLines());
        $this->assertTrue($collection->getCookies()->isOff());
        $this->assertSame($overrides, config('sentry.data_collection'));

        config(['sentry.data_collection' => ['http_headers' => ['mode' => 'off']]]);
        $headers = $this->app->make(ClientBuilder::class)->getOptions()->getDataCollection()->getHttpHeaders();
        $this->assertTrue($headers['request']->isOff());
        $this->assertTrue($headers['response']->isOff());
    }

    public function test_invalid_rules_cannot_restore_the_sdks_permissive_collection_defaults(): void
    {
        $this->requireDataCollection();

        config(['sentry.data_collection' => [
            'cookies' => false,
            'http_headers' => ['request' => ['mode' => 'OFF']],
            'http_bodies' => ['unknown'],
            'url_query_params' => ['mode' => 'none'],
            'stack_frame_variables' => 'false',
        ]]);
        $this->client();
        $collection = $this->app->make(HubInterface::class)->getClient()->getOptions()->getDataCollection();

        $this->assertTrue($collection->getCookies()->isOff());
        $this->assertSame(['User-Agent'], $collection->getHttpHeaders()['request']->getTerms());
        $this->assertSame([], $collection->getHttpBodies());
        $this->assertTrue($collection->getUrlQueryParams()->isOff());
        $this->assertTrue($collection->getStackFrameVariables()->isOff());

        config(['sentry.data_collection' => [
            'cookies' => [],
            'url_query_params' => [],
            'http_headers' => ['request' => [], 'response' => []],
            'stack_frame_variables' => [],
        ]]);
        $empty = $this->app->make(ClientBuilder::class)->getOptions()->getDataCollection();
        $this->assertTrue($empty->getCookies()->isOff());
        $this->assertTrue($empty->getUrlQueryParams()->isOff());
        $this->assertSame(['User-Agent'], $empty->getHttpHeaders()['request']->getTerms());
        $this->assertTrue($empty->getHttpHeaders()['response']->isOff());
        $this->assertTrue($empty->getStackFrameVariables()->isOff());
    }

    private function reportOnRequest(): HttpClientInterface
    {
        $http = $this->client();
        $this->app['router']->get('/report', function (HubInterface $hub) {
            $hub->captureException(new RuntimeException('Request failed'));
        });

        return $http;
    }

    private function reportedUsers(HttpClientInterface $http): array
    {
        return array_map(
            fn (string $body) => json_decode(explode("\n", $body)[2], true, flags: JSON_THROW_ON_ERROR)['user'] ?? null,
            $http->sent,
        );
    }

    public function test_php_errors_follow_the_current_user_without_keeping_an_id_after_logout(): void
    {
        $http = $this->reportOnRequest();
        $this->actingAs((new User)->forceFill(['id' => 42, 'email' => 'private@example.test']));
        $this->get('/report')->assertOk();
        auth()->logout();
        $this->get('/report')->assertOk();
        $this->actingAs(new GenericUser(['id' => 73]));
        $this->get('/report')->assertOk();

        $this->assertSame([['id' => '42'], null, ['id' => '73']], $this->reportedUsers($http));
    }

    public function test_before_send_receives_only_the_id_and_can_remove_it_or_drop_the_error(): void
    {
        $seen = [];
        config(['sentry.before_send' => function (Event $event, EventHint $hint) use (&$seen) {
            $seen[] = [$event->getUser(), $hint->exception->getMessage()];

            return count($seen) === 1 ? $event->setUser(null) : null;
        }]);
        $http = $this->reportOnRequest();
        $this->actingAs((new User)->forceFill(['id' => 42, 'email' => 'private@example.test', 'username' => 'private']));
        $this->get('/report')->assertOk();
        $this->get('/report')->assertOk();

        $this->assertEquals(array_fill(0, 2, [new UserDataBag('42'), 'Request failed']), $seen);
        $this->assertSame([null], $this->reportedUsers($http));
    }

    public function test_disabling_automatic_ids_preserves_explicit_users(): void
    {
        config(['rustrak.user_id' => false]);
        $http = $this->reportOnRequest();
        $this->actingAs(new GenericUser(['id' => 42]));
        $this->get('/report')->assertOk();
        $this->app->make(HubInterface::class)->withScope(function (Scope $scope) {
            $scope->setUser(['id' => '73']);
            $this->get('/report')->assertOk();
        });

        $this->assertSame([null, ['id' => '73']], $this->reportedUsers($http));
    }

    public function test_automatic_ids_never_merge_with_an_explicit_user_or_bypass_validation(): void
    {
        config(['rustrak.privacy' => false]);
        $http = $this->reportOnRequest();
        $this->actingAs(new GenericUser(['id' => 42]));
        $this->app->make(HubInterface::class)->withScope(function (Scope $scope) {
            $scope->setUser(['username' => 'explicit']);
            $this->get('/report')->assertOk();
        });
        $this->actingAs(new GenericUser(['id' => 'private@example.test']));
        $this->get('/report')->assertOk();
        $this->actingAs(new GenericUser(['id' => 73]));
        $this->get('/report')->assertOk();

        [$explicit, $invalid, $valid] = $this->reportedUsers($http);
        $this->assertSame('explicit', $explicit['username']);
        $this->assertNull($explicit['id']);
        $this->assertNull($invalid);
        $this->assertSame('73', $valid['id']);
    }

    public function test_an_unresolved_guard_is_never_asked_to_authenticate_and_a_failing_identifier_keeps_the_error(): void
    {
        $http = $this->reportOnRequest();
        $lookups = 0;
        config(['auth.guards.api' => ['driver' => 'token-test']]);
        auth()->viaRequest('token-test', function () use (&$lookups) {
            $lookups++;
        });
        $this->actingAs(new GenericUser(['id' => 42]));
        auth()->shouldUse('api');
        auth()->guard();
        $this->get('/report')->assertOk();
        $this->actingAs(new class([]) extends GenericUser
        {
            public function getAuthIdentifier()
            {
                throw new RuntimeException('Unavailable identifier');
            }
        }, 'api');
        $this->get('/report')->assertOk();

        $this->assertSame(0, $lookups);
        $this->assertSame([null, null], $this->reportedUsers($http));
        $this->assertStringContainsString('Request failed', $http->sent[1]);
    }

    public function test_console_errors_and_http_transactions_do_not_inherit_the_laravel_id(): void
    {
        $http = $this->client();
        $this->actingAs(new GenericUser(['id' => 42]));
        $this->app->make(HubInterface::class)->captureMessage('Console');
        $this->app['router']->get('/trace', function (HubInterface $hub) {
            $hub->captureEvent(Event::createTransaction()
                ->setTransaction('GET /trace')
                ->setStartTimestamp(microtime(true) - 0.1)
                ->setTimestamp(microtime(true)));
        });
        $this->get('/trace')->assertOk();

        $this->assertSame([null, null], $this->reportedUsers($http));
    }

    public function test_user_info_opt_in_reports_only_the_authenticated_user_id(): void
    {
        $this->requireDataCollection();

        config(['sentry.data_collection' => ['user_info' => true]]);
        $http = $this->client();
        $user = (new User)->forceFill(['id' => 42, 'email' => 'private@example.test']);
        event(new Authenticated('web', $user));
        $this->app->make(HubInterface::class)->captureMessage('Signed in');

        $this->assertCount(1, $http->sent);
        $event = json_decode(explode("\n", $http->sent[0])[2], true);
        $this->assertSame(['id' => '42'], $event['user']);
    }

    public function test_explicit_legacy_privacy_choices_are_preserved(): void
    {
        $this->requireDataCollection();

        config(['sentry.send_default_pii' => true]);
        $this->client();
        $this->assertNull($this->app->make(ClientBuilder::class)->getOptions()->getDataCollection());

        config(['sentry.send_default_pii' => false, 'sentry.context_lines' => null]);
        $this->assertNull($this->app->make(ClientBuilder::class)->getOptions()->getDataCollection());

        config(['sentry.data_collection' => ['user_info' => true]]);
        $collection = $this->app->make(ClientBuilder::class)->getOptions()->getDataCollection();
        $this->assertSame(0, $collection->getFrameContextLines());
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
