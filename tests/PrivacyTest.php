<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use TheRealEdatta\Rustrak\Privacy\Redactor;

class PrivacyTest extends TestCase
{
    public function test_default_filter_keeps_diagnostics_and_removes_request_and_user_data(): void
    {
        $this->assertTrue(config('rustrak.privacy'));
        $event = $this->forwarded([
            'message' => 'Cannot email person@example.org',
            'request' => [
                'method' => 'POST',
                'url' => 'https://app.example.test/resetear-password/private-id?email=private#private',
                'headers' => ['Authorization' => 'Bearer private'],
                'cookies' => ['sid' => 'private'],
                'env' => ['REMOTE_ADDR' => 'private'],
                'query_string' => 'name=private',
                'data' => ['name' => 'private'],
            ],
            'user' => ['id' => 42, 'email' => 'private', 'username' => 'private', 'ip_address' => 'private', 'data' => ['id' => 'private']],
            'extra' => ['api_key' => 'private', 'url' => 'https://demo:private@db.test/path'],
            'breadcrumbs' => [
                ['message' => 'a[aria-label="Edit private"]'],
                ['message' => 'GET /dashboard?name=private', 'category' => 'http'],
            ],
            'exception' => ['values' => [[
                'type' => 'TypeError',
                'value' => 'Invalid argument',
                'stacktrace' => ['frames' => [[
                    'filename' => '/assets/app.js?personal=private',
                    'abs_path' => 'https://app.example.test/assets/app.js?private',
                    'function' => 'save', 'lineno' => 17, 'vars' => ['arg' => 'private'],
                ]]],
            ]]],
            'debug_meta' => ['images' => [['type' => 'sourcemap', 'debug_id' => 'abc', 'code_file' => 'app.js?private']]],
            'detail' => [new stdClass, [], 1.0, false, null],
        ]);

        $this->assertStringNotContainsString('private', json_encode($event));
        $this->assertSame('Cannot email [email]', $event->message);
        $this->assertSame(['id' => '42'], (array) $event->user);
        $this->assertSame('POST', $event->request->method);
        $this->assertSame('https://db.test/path', $event->extra->url);
        $this->assertSame('https://app.example.test/resetear-password/[Filtered]', $event->request->url);
        $this->assertSame('a[Filtered]', $event->breadcrumbs[0]->message);
        $this->assertSame('GET /dashboard', $event->breadcrumbs[1]->message);
        $this->assertSame('app.js', $event->debug_meta->images[0]->code_file);
        $this->assertSame('abc', $event->debug_meta->images[0]->debug_id);
        $this->assertSame('Invalid argument', $event->exception->values[0]->value);
        $frame = $event->exception->values[0]->stacktrace->frames[0];
        $this->assertSame('/assets/app.js', $frame->filename);
        $this->assertSame(17, $frame->lineno);
        $this->assertInstanceOf(stdClass::class, $event->detail[0]);
        $this->assertSame([[], 1.0, false, null], array_slice($event->detail, 1, 4));
    }

    public function test_grouping_keeps_distinct_context_lines_and_application_fingerprints(): void
    {
        foreach (['throw new RuntimeException("First");', 'throw new RuntimeException("Second");'] as $line) {
            $event = $this->forwarded([
                'transaction' => 'GET /contacts/{id?}',
                'fingerprint' => ['{{ default }}', 'contacts'],
                'exception' => ['values' => [[
                    'type' => 'RuntimeException',
                    'stacktrace' => ['frames' => [['function' => 'save', 'context_line' => $line]]],
                ]]],
            ]);

            $this->assertSame($line, $event->exception->values[0]->stacktrace->frames[0]->context_line);
            $this->assertSame(['{{ default }}', 'contacts'], $event->fingerprint);
            $this->assertSame('GET /contacts/{id?}', $event->transaction);
        }
    }

    public function test_long_paths_are_scanned_once_and_keep_their_full_text(): void
    {
        $path = str_repeat('/', 131072).'end';
        $input = (object) ['message' => $path.' GET /contacts?name=private'];
        $filter = new Redactor;

        $start = hrtime(true);
        $event = $filter($input, 'event');
        $elapsed = hrtime(true) - $start;

        $this->assertSame($path.' GET /contacts', $event->message);
        // A generous ceiling for a sub-millisecond operation guards against quadratic rescanning.
        $this->assertLessThan(1_000_000_000, $elapsed);
    }

    public function test_class_methods_and_package_versions_survive_credential_redaction(): void
    {
        $methods = [
            'App\Http\Controllers\ResetPassword::store',
            'App\Http\Controllers\ResetPassword::show',
            'ValidateCsrfToken::handle',
            'AppSecret::read',
        ];
        $event = $this->forwarded([
            'fingerprint' => $methods,
            'message' => 'vue@3.4.1 failed for private@example.org',
            'extra' => ['text' => 'password: private token=private', 'order' => 'Update of order 1234 failed'],
        ]);
        $this->assertSame($methods, $event->fingerprint);
        $this->assertSame('vue@3.4.1 failed for [email]', $event->message);
        $this->assertSame('password: [Filtered] token=[Filtered]', $event->extra->text);
        $this->assertSame('Update of order 1234 failed', $event->extra->order);
    }

    public function test_only_the_sanitized_user_agent_is_kept_from_request_headers(): void
    {
        foreach (['User-Agent' => 'Mozilla/5.0', 'user-agent' => ['Mozilla/5.0']] as $name => $agent) {
            $event = $this->forwarded(['request' => ['headers' => [
                $name => $agent,
                'Referer' => 'private',
                'Cookie' => 'private',
                'Authorization' => 'private',
                'X-Forwarded-For' => 'private',
            ]]]);
            $this->assertSame(['User-Agent' => 'Mozilla/5.0'], (array) $event->request->headers);
        }

        $event = $this->forwarded(['request' => ['headers' => ['User-Agent' => 'App/1.0 private@example.test']]]);
        $this->assertSame('App/1.0 [email]', $event->request->headers->{'User-Agent'});
    }

    public function test_only_numeric_ai_usage_is_exempt_from_token_filtering(): void
    {
        $event = $this->forwarded(['attributes' => [
            'gen_ai.usage.input_tokens' => 80,
            'gen_ai.usage.output_tokens' => ['type' => 'integer', 'value' => 20],
            'gen_ai.usage.cache_read.input_tokens' => 50,
            'gen_ai.usage.total_tokens' => 'private',
            'gen_ai.access_token' => 'private',
            'access_token' => 999,
        ]], 'span');

        $this->assertEquals((object) [
            'gen_ai.usage.input_tokens' => 80,
            'gen_ai.usage.output_tokens' => (object) ['type' => 'integer', 'value' => 20],
            'gen_ai.usage.cache_read.input_tokens' => 50,
        ], $event->attributes);
    }

    public function test_text_and_json_credentials_are_redacted(): void
    {
        $event = $this->forwarded(['extra' => [
            'private%40example.org' => 'private@example.org',
            'errors' => [
                'Bearer private', 'Basic private', 'api_key=private', 'token: private',
                'Authorization: Token private', 'Cookie: laravel_session=private', 'mysql://root:private@db.test/app',
                'eyJprivate.eyJprivate.private', '/activar/private', '/password/reset/private',
                'Failed with {"password":"private with spaces","client_secret": "private\" private"}',
                "SQLSTATE[23000]: Duplicate entry 'private name' for key 'unique' (Connection: mysql, SQL: insert into private)",
            ],
            'client_ip' => 'private',
        ]]);
        $this->assertStringNotContainsString('private', json_encode($event));
        $this->assertStringContainsString('SQLSTATE[23000]', json_encode($event));
        $this->assertStringContainsString('unique', json_encode($event));
    }

    public function test_user_ids_are_strings_in_events_and_attributes(): void
    {
        foreach ([0, 42, '0042', '01900c58-01fa-7152-aa2a-36f90b67d223', '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $id) {
            $event = $this->forwarded([
                'user' => ['id' => $id, 'name' => 'private'],
                'extra' => ['user' => ['id' => 99]],
                'attributes' => ['user.id' => $id, 'sentry.user.id' => ['value' => $id, 'type' => 'private']],
            ]);

            $this->assertSame(['id' => (string) $id], (array) $event->user);
            $this->assertFalse(property_exists($event->extra, 'user'));
            $this->assertSame((string) $id, $event->attributes->{'user.id'});
            $this->assertSame(['value' => (string) $id, 'type' => 'string'], (array) $event->attributes->{'sentry.user.id'});
        }
    }

    public function test_invalid_user_ids_are_dropped_instead_of_grouping_users_under_a_placeholder(): void
    {
        foreach (['private@example.org', '+34600123456', '12345678Z', '192.0.2.1', 'Alice', '1e3', '', -1, 1.5, true, null, ['private']] as $id) {
            $event = $this->forwarded([
                'user' => ['id' => $id, 'email' => 'private'],
                'attributes' => ['user.id' => ['value' => $id], 'sentry.user.id' => $id],
            ]);

            $this->assertFalse(property_exists($event, 'user'));
            $this->assertSame([], (array) $event->attributes);
        }
    }

    public function test_database_errors_drop_the_query_even_if_the_connection_has_changed(): void
    {
        $sql = 'insert into contacts (name, city) values (?, \'private city\')';
        $message = function (bool $mask) use ($sql): string {
            config()->set('database.connections.masked', [
                'driver' => 'sqlite', 'database' => ':memory:', 'mask_bindings_in_exception_messages' => $mask,
            ]);
            DB::purge('masked');
            try {
                DB::connection('masked')->insert($sql, ['private name']);
            } catch (QueryException $error) {
                return $error->getMessage();
            }
        };

        $original = $message(false);
        $this->assertStringContainsString('private name', $original);

        // By the time the SDK reports the first error, the same connection name can have different settings.
        $masked = $message(true);
        foreach ([$original, $masked] as $error) {
            $this->assertStringEndsWith('no such table: contacts [SQL]', $this->forwarded(['message' => $error])->message);
        }
    }

    public function test_ambiguous_or_clipped_database_errors_never_keep_the_query(): void
    {
        foreach ([
            'Failed (Connection: pgsql, SQL: select private)' => 'Failed [SQL]',
            'Failed (Connection: mysql:tenant, SQL: select private)' => 'Failed [SQL]',
            'Failed (Connection: unknown, SQL: select private) private' => 'Failed [SQL]',
            'Failed (Connection: mysql, SQL: select ?) then (Connection: pgsql, SQL: select private)' => 'Failed [SQL]',
            'Failed (Connection: mysql) (Connection: pgsql, SQL: select private)' => 'Failed [SQL]',
            'Failed (Connection: pgsql, SQL: insert into contacts (name) values (private {clipped}' => 'Failed [SQL]',
            'Failed (Connection: none)' => 'Failed (Connection: none)',
        ] as $message => $expected) {
            $this->assertSame($expected, $this->forwarded(['message' => $message])->message);
        }
    }

    public function test_database_errors_keep_columns_and_hide_offending_values(): void
    {
        $event = $this->forwarded(['extra' => [
            'postgres' => 'DETAIL: Key (dni)=(12345678Z) already exists.',
            'mysql' => "Incorrect integer value: 'Ana López' for column 'age' at row 1",
        ]]);
        $this->assertSame('DETAIL: Key (dni)=([Filtered]) already exists.', $event->extra->postgres);
        $this->assertSame("Incorrect integer value: [Filtered] for column 'age' at row 1", $event->extra->mysql);
    }

    public function test_truncated_sql_values_and_comments_are_redacted_to_the_end(): void
    {
        $event = $this->forwarded(['extra' => [
            "select 'private\\",
            'select "private\\',
            "select /* private\nmore private data",
            "select /* private * note **/ id from contacts where name = 'private' and active = 1",
        ]]);

        $this->assertSame([
            'select ?',
            'select ?',
            'select ?',
            'select ? id from contacts where name = ? and active = ?',
        ], $event->extra);
    }

    public function test_long_unterminated_sql_is_filtered_without_rescanning(): void
    {
        $filter = new Redactor;
        foreach (["'\\", '"\\', '/*1'] as $fragment) {
            $input = (object) ['message' => 'select '.str_repeat($fragment, 65536)];
            $start = hrtime(true);
            $event = $filter($input, 'event');
            $elapsed = hrtime(true) - $start;

            $this->assertSame('select ?', $event->message);
            $this->assertLessThan(1_000_000_000, $elapsed);
        }
    }

    public function test_sql_templates_keep_distinct_quoted_identifiers_and_redact_quoted_values(): void
    {
        $queries = [
            'select * from "contacts" where "id" = ?',
            'select * from "invoices" where "id" = ?',
            'select * from users where name = "private"',
            'select * from "public"."contacts" where "contacts"."id" = ?',
        ];
        $event = $this->forwarded(['spans' => array_map(
            fn ($sql) => ['op' => 'db.sql.query', 'description' => $sql], $queries
        )], 'transaction');

        $this->assertSame($queries[0], $event->spans[0]->description);
        $this->assertSame($queries[1], $event->spans[1]->description);
        $this->assertSame('select * from users where name = ?', $event->spans[2]->description);
        $this->assertSame($queries[3], $event->spans[3]->description);
    }

    public function test_sql_templates_survive_without_bindings_or_literal_values(): void
    {
        $sql = 'select * from users where id = ? and name = ?';
        $event = $this->forwarded([
            'transaction' => 'App\Jobs\SendDigest',
            'timestamp' => 15.5,
            'spans' => [
                ['op' => 'db.sql.query', 'description' => $sql, 'data' => ['db.sql.bindings' => [1234, 'private']]],
                ['op' => 'db.sql.query', 'description' => "select * from users where id = 1234 and name = 'private''s name'",
                    'data' => ['db.query.parameter.0' => 'private']],
                ['op' => 'db.sql.query', 'description' => "call find_contact('private')"],
            ],
            'breadcrumbs' => [['category' => 'db.sql.query', 'message' => $sql, 'data' => ['bindings' => ['private']]]],
        ], 'transaction');

        $this->assertStringNotContainsString('private', json_encode($event));
        $this->assertStringNotContainsString('1234', json_encode($event));
        $this->assertSame('App\Jobs\SendDigest', $event->transaction);
        $this->assertSame(15.5, $event->timestamp);
        $this->assertSame($sql, $event->spans[0]->description);
        $this->assertSame($sql, $event->spans[1]->description);
        $this->assertSame('call find_contact(?)', $event->spans[2]->description);
        $this->assertSame($sql, $event->breadcrumbs[0]->message);
    }

    public function test_streamed_span_attributes_are_cleaned_recursively(): void
    {
        $span = $this->forwarded(['version' => 2, 'items' => [['attributes' => [
            'user.id' => ['value' => 42, 'type' => 'integer', 'name' => 'private'],
            'sentry.user.id' => ['value' => ['name' => 'private']],
            'user.email' => ['value' => 'private'],
            'sentry.user.username' => ['value' => 'private'],
            'http.request.header.x-test' => ['value' => 'private'],
            'http.response.body' => ['value' => 'private'],
            'url.query' => ['value' => 'private'],
            'url.full' => ['value' => '/users?name=private'],
            'db.query.text' => ['value' => "select * from users where name = 'private'"],
            'db.query.parameter.name' => ['value' => 'private'],
        ]]]], 'span');

        $this->assertStringNotContainsString('private', json_encode($span));
        $attributes = $span->items[0]->attributes;
        $this->assertEquals((object) ['value' => '42', 'type' => 'string'], $attributes->{'user.id'});
        $this->assertFalse(property_exists($attributes, 'sentry.user.id'));
        $this->assertSame('/users', $attributes->{'url.full'}->value);
        $this->assertSame('select * from users where name = ?', $attributes->{'db.query.text'}->value);
    }

    public function test_a_custom_filter_replaces_the_default_and_can_discard_items(): void
    {
        config()->set('rustrak.privacy_filter', 'app.filter');
        $this->app->bind('app.filter', fn () => fn (stdClass $item, string $type) => $type === 'transaction'
            ? null : (object) ['message' => 'custom '.$item->user]);

        $this->assertEquals((object) ['message' => 'custom test'], $this->forwarded(['user' => 'test']));
        $this->sendEnvelope(self::HEADER."\n{\"type\":\"transaction\"}\n{}")->assertNoContent();
        Http::assertSentCount(1);

        config()->set('rustrak.privacy', false);
        $this->assertSame('original', $this->forwarded(['user' => 'original'])->user);
    }

    public function test_invalid_settings_keep_filtering_and_warn_once_per_hour(): void
    {
        Log::spy();
        foreach (['hgih', '', null, 'none', '0'] as $setting) {
            config()->set('rustrak.privacy', $setting);
            $this->assertSame('[email]', $this->forwarded(['message' => 'private@example.org'])->message);
        }
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'RUSTRAK_PRIVACY'));

        $this->travel(61)->minutes();
        $this->sendEnvelope()->assertOk();
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_filter_failures_never_send_or_log_the_original(): void
    {
        Log::spy();
        Http::fake();
        config()->set('rustrak.privacy_filter', 'MissingFilter');
        $this->sendEnvelope()->assertStatus(503)->assertContent('');

        config()->set('rustrak.privacy_filter', Redactor::class);
        $this->app->bind(Redactor::class, fn () => fn () => throw new RuntimeException('private input'));
        $this->sendEnvelope()->assertStatus(503)->assertContent('');
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => ! str_contains($message, 'private'));
    }

    public function test_a_broken_warning_channel_does_not_prevent_filtering(): void
    {
        config()->set('rustrak.privacy', 'typo');
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('unavailable'));

        $event = $this->forwarded(['message' => 'private@example.test']);
        $this->assertSame('[email]', $event->message);
    }

    private function forwarded(array $event, string $type = 'event'): stdClass
    {
        Http::fake();
        $body = self::HEADER."\n".json_encode(['type' => $type])."\n".json_encode($event, JSON_PRESERVE_ZERO_FRACTION);
        $this->sendEnvelope($body)->assertOk();

        return json_decode(explode("\n", Http::recorded()->last()[0]->body())[2], false, 64, JSON_THROW_ON_ERROR);
    }
}
