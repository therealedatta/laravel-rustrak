<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\BackupGlobals;

class TunnelTest extends TestCase
{
    #[BackupGlobals(true)]
    public function test_the_browser_dsn_setting_controls_forwarding(): void
    {
        Http::fake();
        $_SERVER['SENTRY_BROWSER_DSN'] = 'https://js@receiver.example.test/7';
        config()->set('rustrak', require __DIR__.'/../config/rustrak.php');

        $this->sendEnvelope()->assertOk();

        $request = Http::recorded()->sole()[0];
        $this->assertSame('https://receiver.example.test/api/7/envelope/?sentry_version=7&sentry_key=js', $request->url());
    }

    public function test_a_disabled_tunnel_returns_not_found_without_a_warning(): void
    {
        Http::fake();
        Log::spy();

        foreach ([false, null, ''] as $setting) {
            config()->set('rustrak.browser_dsn', $setting);
            $this->sendEnvelope()->assertNotFound();
        }

        Http::assertNothingSent();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_true_selects_the_php_project_even_when_the_placeholder_id_is_different(): void
    {
        Http::fake();
        config()->set('rustrak.dsn', 'http://phpKey@receiver.example.test:9000/42');

        $this->sendEnvelope(url: '/monitoring?project=7&sentry_key=other')->assertOk()->assertContent('');

        $request = Http::recorded()->sole()[0];
        $this->assertSame('http://receiver.example.test:9000/api/42/envelope/?sentry_version=7&sentry_key=phpKey', $request->url());
        $this->assertObjectNotHasProperty('dsn', json_decode(explode("\n", $request->body())[0]));
    }

    public function test_a_private_browser_receiver_works_with_or_without_a_php_dsn(): void
    {
        Http::fake();
        config()->set('rustrak.browser_dsn', 'https://jsKey@other.example.test/8/');

        $this->sendEnvelope()->assertOk();
        config()->set('rustrak.dsn', null);
        $this->sendEnvelope()->assertOk();

        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('https://other.example.test/api/8/envelope/?sentry_version=7&sentry_key=jsKey', $request->url());
        }
    }

    public function test_an_invalid_browser_setting_never_falls_back_to_the_php_project(): void
    {
        Http::fake();
        Log::spy();
        foreach (['https://secret@other.test/prefix/7', 'https://secret@other.test/0', 'https://secret@other.test/7?extra', 'yes', 1] as $dsn) {
            config()->set('rustrak.browser_dsn', $dsn);
            $this->sendEnvelope()->assertNotFound();
        }

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $message) => str_contains($message, 'SENTRY_BROWSER_DSN') && ! str_contains($message, 'secret'));
    }

    public function test_a_missing_or_different_envelope_dsn_cannot_change_the_destination(): void
    {
        Http::fake();
        config()->set('rustrak.browser_dsn', 'https://js@receiver.example.test/7');

        foreach ([true, false] as $privacy) {
            config()->set('rustrak.privacy', $privacy);
            foreach (['{}', '{"dsn":"https://other@elsewhere.example.test:8443/99"}'] as $header) {
                $body = $header."\n".'{"type":"event"}'."\n{}";
                $this->sendEnvelope($body)->assertOk();
            }
        }

        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('https://receiver.example.test/api/7/envelope/?sentry_version=7&sentry_key=js', $request->url());
        }
    }

    public function test_the_tunnel_requires_a_json_object_header_even_without_redaction(): void
    {
        Http::fake();

        foreach ([true, false] as $privacy) {
            config()->set('rustrak.privacy', $privacy);
            foreach (['not json', '[]', 'null', '"text"'] as $header) {
                $this->sendEnvelope($header."\n".'{"type":"event"}'."\n{}")->assertStatus(400);
            }
            $this->sendEnvelope('{}')->assertNoContent();
        }

        Http::assertNothingSent();
    }

    public function test_sdk_11_streamed_spans_keep_their_media_type_count_and_trace_relationships(): void
    {
        Http::fake();
        $body = file_get_contents(__DIR__.'/Fixtures/sentry-browser-11.29-span.envelope');
        $this->sendEnvelope(gzencode($body), server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertOk();

        $request = Http::recorded()->sole()[0];
        [$header, $item, $json] = explode("\n", gzdecode($request->body()));
        $this->assertObjectNotHasProperty('dsn', json_decode($header));
        $this->assertSame('application/vnd.sentry.items.span.v2+json', json_decode($item)->content_type);
        $this->assertSame(2, json_decode($item)->item_count);
        $this->assertSame(strlen($json), json_decode($item)->length);
        $this->assertEquals(json_decode(explode("\n", $body)[2]), json_decode($json));
    }
}
