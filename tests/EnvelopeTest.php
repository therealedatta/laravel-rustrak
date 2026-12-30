<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EnvelopeTest extends TestCase
{
    public function test_it_only_forwards_the_envelope_to_the_configured_receiver(): void
    {
        config()->set('rustrak.privacy', false);
        Http::fake(function (Request $request, array $options) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('http://receiver.example.test:9000/api/1/envelope/?sentry_version=7&sentry_key=server', $request->url());
            $this->assertSame(self::ENVELOPE, $request->body());
            $this->assertTrue($request->hasHeader('Content-Type', 'application/x-sentry-envelope'));
            $this->assertFalse($options['allow_redirects']);
            $this->assertEquals(1, $options['connect_timeout']);
            $this->assertEquals(3, $options['timeout']);

            foreach (['Cookie', 'Authorization', 'Referer', 'X-Forwarded-For', 'X-Sentry-Auth'] as $header) {
                $this->assertFalse($request->hasHeader($header));
            }

            return Http::response('private response', 202, ['Set-Cookie' => 'private=value', 'X-Private' => 'local']);
        });

        $this->sendEnvelope(url: self::PATH.'?sentry_key=other&project=7&url=https://ignored.example.test', server: [
            'HTTP_COOKIE' => 'session=test',
            'HTTP_AUTHORIZATION' => 'Bearer test',
            'HTTP_REFERER' => 'https://app.example.test/private',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1',
            'HTTP_X_SENTRY_AUTH' => 'ignored',
        ])->assertStatus(202)->assertContent('')->assertHeaderMissing('Set-Cookie')->assertHeaderMissing('X-Private');

        Http::assertSentCount(1);
    }

    public function test_the_frontend_and_backend_can_share_a_project(): void
    {
        config()->set('rustrak.dsn', 'https://browser@private.example.test/7');
        Http::fake();

        $this->sendEnvelope()->assertOk()->assertHeader('X-RateLimit-Limit', '60');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://private.example.test/api/7/envelope/?sentry_version=7&sentry_key=browser');
    }

    public function test_it_accepts_gzip_without_rewriting_the_payload(): void
    {
        config()->set('rustrak.privacy', false);
        Http::fake();
        $body = gzencode(self::ENVELOPE);

        $this->sendEnvelope($body, server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertOk();

        Http::assertSent(fn (Request $request) => gzdecode($request->body()) === self::ENVELOPE
            && $request->hasHeader('Content-Encoding', 'gzip'));
    }

    public function test_it_rejects_empty_or_unsupported_requests(): void
    {
        Http::fake();

        $this->sendEnvelope('')->assertStatus(400);
        $this->sendEnvelope(server: ['HTTP_CONTENT_ENCODING' => 'unknown'])->assertStatus(415);

        Http::assertNothingSent();
    }

    public function test_the_limit_applies_to_the_actual_bytes(): void
    {
        config()->set('rustrak.privacy', false);
        Http::fake();
        $prefix = self::HEADER."\n".'{"type":"event"}'."\n".'{"message":"';
        $body = $prefix.str_repeat('x', 1_048_576 - strlen($prefix) - 2).'"}';

        $this->sendEnvelope($body)->assertOk();
        $this->sendEnvelope($body.'x', server: ['CONTENT_LENGTH' => '1'])->assertStatus(413);

        Http::assertSentCount(1);
    }

    public function test_the_tunnel_only_accepts_posts(): void
    {
        Http::fake();

        $this->get(self::PATH)->assertStatus(405);
        $this->put(self::PATH)->assertStatus(405);

        Http::assertNothingSent();
    }

    public function test_a_missing_or_malformed_receiver_disables_delivery(): void
    {
        Http::fake();

        foreach ([null, false, '', 'not-a-dsn', 'ftp://test@example.test/7', 'https://example.test/7',
            'https://user:pass@example.test/7', 'https://key@example.test/0', 'https://key@example.test/7?extra',
            'https://key@example.test/prefix/7'] as $invalid) {
            config()->set('rustrak.dsn', $invalid);
            $this->sendEnvelope()->assertNotFound();
        }

        Http::assertNothingSent();
    }

    public function test_an_invalid_dsn_is_logged_once_without_exposing_it(): void
    {
        Log::spy();
        config()->set('rustrak.dsn', 'https://user:secret@example.test/7');

        $this->sendEnvelope()->assertNotFound();
        $this->sendEnvelope()->assertNotFound();

        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $message) => ! str_contains($message, 'secret'));
    }

    public function test_invalid_dsn_warnings_are_limited_to_one_per_hour_per_application(): void
    {
        Log::spy();
        config()->set('rustrak.dsn', null);

        $this->sendEnvelope()->assertNotFound();
        config()->set('app.url', 'https://second.example.test');
        $this->sendEnvelope()->assertNotFound();
        $this->sendEnvelope()->assertNotFound();
        Log::shouldHaveReceived('warning')->twice();

        $this->travel(61)->minutes();
        $this->sendEnvelope()->assertNotFound();
        Log::shouldHaveReceived('warning')->times(3);
    }

    public function test_invalid_dsn_warnings_use_the_limiter_cache(): void
    {
        Log::spy();
        config()->set('rustrak.dsn', null);
        config()->set('cache.limiter', 'array');
        config()->set('cache.default', 'unavailable');

        $this->sendEnvelope()->assertNotFound();
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_the_receiver_host_can_contain_underscores(): void
    {
        config()->set('rustrak.dsn', 'http://server@rustrak_server:9000/1');
        Http::fake();

        $this->sendEnvelope()->assertOk();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'http://rustrak_server:9000/api/1/'));
    }

    public function test_an_invalid_rate_limit_uses_the_default(): void
    {
        Http::fake();

        foreach ([true, false, null, '', '0', '-5', 'many'] as $invalid) {
            config()->set('rustrak.requests_per_minute', $invalid);
            $this->sendEnvelope()->assertOk()->assertHeader('X-RateLimit-Limit', '60');
        }
    }

    public function test_the_rate_limit_is_per_ip_and_application(): void
    {
        config()->set('rustrak.requests_per_minute', 2);
        Http::fake();

        $this->sendEnvelope()->assertOk();
        $this->sendEnvelope()->assertOk();
        $this->sendEnvelope()->assertStatus(429)->assertHeader('Retry-After')->assertContent('');
        $this->sendEnvelope(server: ['REMOTE_ADDR' => '192.0.2.55'])->assertOk();

        config()->set('app.url', 'https://second.example.test');
        $this->sendEnvelope()->assertOk();

        Http::assertSentCount(4);
    }
}
