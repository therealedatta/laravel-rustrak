<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReceiverFailureTest extends TestCase
{
    public function test_a_connection_failure_is_not_retried_or_reported(): void
    {
        $this->withoutExceptionHandling();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('private receiver');
        });

        Log::spy();
        $this->sendEnvelope()->assertStatus(502)->assertContent('');
        $this->assertSame(1, $attempts);

        $this->sendEnvelope()->assertStatus(502);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message) => ! str_contains($message, 'private'));
    }

    public function test_the_receiver_cannot_redirect_the_client(): void
    {
        Log::spy();
        Http::fake(fn () => Http::response('', 307, ['Location' => 'https://private.example.test/']));

        $this->sendEnvelope()->assertStatus(502)->assertHeaderMissing('Location');
        Http::assertSentCount(1);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_only_upstream_auth_and_not_found_errors_signal_failed_delivery(): void
    {
        Log::spy();
        Http::fakeSequence()->push('private', 401)->push('private', 403)->push('private', 404);

        $this->sendEnvelope('not json')->assertStatus(400);
        config()->set('rustrak.browser_dsn', false);
        $this->sendEnvelope()->assertNotFound();
        config()->set('rustrak.browser_dsn', true);
        Http::assertNothingSent();
        Log::shouldNotHaveReceived('error');

        foreach ([401, 403, 404] as $index => $status) {
            $this->sendEnvelope()->assertStatus($status)->assertContent('');
            Log::shouldHaveReceived('error')->times($index + 1)->withArgs(fn (string $message) => ! str_contains($message, 'private'));
            $this->travel(61)->minutes();
        }
    }

    public function test_it_relays_rate_limit_headers_without_the_response_body(): void
    {
        Log::spy();
        Http::fake(fn () => Http::response('private', 429, [
            'Retry-After' => '90',
            'X-Sentry-Rate-Limits' => '90:error:project',
        ]));

        $this->sendEnvelope()->assertStatus(429)->assertContent('')
            ->assertHeader('Retry-After', '90')
            ->assertHeader('X-Sentry-Rate-Limits', '90:error:project');
        Log::shouldNotHaveReceived('error');
    }

    public function test_an_upstream_error_does_not_expose_the_response(): void
    {
        Log::spy();
        Http::fake(fn () => Http::response('private error', 503));

        $this->sendEnvelope()->assertStatus(503)->assertContent('');
        Http::assertSentCount(1);
        Log::shouldHaveReceived('error')->once();
    }
}
