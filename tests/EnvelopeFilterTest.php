<?php

namespace TheRealEdatta\Rustrak\Tests;

use Illuminate\Support\Facades\Http;

class EnvelopeFilterTest extends TestCase
{
    public function test_browser_check_ins_are_never_forwarded_even_with_privacy_disabled(): void
    {
        Http::fake();
        $checkIn = '{"type":"check_in"}'."\n".'{"monitor_slug":"nightly","status":"ok"}'."\n";

        foreach ([true, false] as $privacy) {
            config()->set('rustrak.privacy', $privacy);
            $this->sendEnvelope(self::HEADER."\n".$checkIn)->assertNoContent();
        }

        Http::assertNothingSent();
    }

    public function test_a_mixed_browser_envelope_keeps_the_error_but_not_the_check_ins(): void
    {
        Http::fake();
        $status = json_encode(['monitor_slug' => 'nightly', 'status' => 'ok'], JSON_PRETTY_PRINT);
        $checkIn = json_encode(['type' => 'check_in', 'length' => strlen($status)])."\n".$status."\n";
        $event = '{"type":"event"}'."\n".'{"message":"check_in contact@example.test"}'."\n";
        $body = self::HEADER."\n".$checkIn.$event.$checkIn;

        $this->sendEnvelope($body)->assertOk();
        $filtered = Http::recorded()->sole()[0]->body();
        $this->assertStringNotContainsString('nightly', $filtered);
        $this->assertStringContainsString('check_in [email]', $filtered);

        config()->set('rustrak.privacy', false);
        $this->sendEnvelope(gzencode($body), server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertOk();
        $this->assertSame(self::HEADER."\n".$event, gzdecode(Http::recorded()->last()[0]->body()));
    }

    public function test_the_browser_cannot_send_malformed_items_when_redaction_is_off(): void
    {
        Http::fake();
        config()->set('rustrak.privacy', false);
        $this->sendEnvelope(self::ENVELOPE.'{"type":"check_in","length":20}'."\n{}")->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_it_recalculates_byte_lengths_and_skips_binary_items_without_losing_the_next_event(): void
    {
        Http::fake();
        $id = str_repeat('a', 32);
        $header = json_encode(['event_id' => $id, 'trace' => ['user_id' => 'private'], 'dsn' => 'https://public@app.example.test/1']);
        $event = json_encode(['message' => '¡Falló! private@example.test'], JSON_PRETTY_PRINT);
        $attachment = "private\n\x00\xff\n{\"type\":\"event\"}\n{}";
        $envelope = $header."\n"
            .json_encode(['type' => 'event', 'length' => strlen($event), 'private' => 'extra'])."\n".$event."\n"
            .json_encode(['type' => 'attachment', 'length' => strlen($attachment)])."\n".$attachment."\n"
            ."{\"type\":\"transaction\"}\n{\"timestamp\":12}";

        $this->sendEnvelope($envelope)->assertOk();

        $body = Http::recorded()->sole()[0]->body();
        $this->assertStringNotContainsString('private', $body);
        $lines = explode("\n", $body);
        $this->assertCount(6, $lines);
        $this->assertSame(['event_id' => $id], json_decode($lines[0], true));
        $this->assertSame(['type' => 'event', 'length' => strlen($lines[2])], json_decode($lines[1], true));
        $this->assertSame('¡Falló! [email]', json_decode($lines[2])->message);
        $this->assertSame(['type' => 'transaction', 'length' => strlen($lines[4])], json_decode($lines[3], true));
        $this->assertSame(12, json_decode($lines[4])->timestamp);
    }

    public function test_gzip_is_filtered_before_recompression(): void
    {
        Http::fake();
        $body = str_replace('"test"', '"test@example.org"', self::ENVELOPE);
        $this->sendEnvelope(gzencode($body), server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertOk();
        $request = Http::recorded()->sole()[0];
        $this->assertTrue($request->hasHeader('Content-Encoding', 'gzip'));
        $body = gzdecode($request->body());
        $this->assertStringContainsString('[email]', $body);
        $this->assertStringNotContainsString('test', $body);
    }

    public function test_malformed_envelopes_never_reach_the_receiver(): void
    {
        Http::fake();
        foreach ([
            self::HEADER."\n{}\n{}",
            self::HEADER."\n{\"type\":\"event\"}\nnull",
            self::HEADER."\n{\"type\":\"event\",\"length\":-1}\n{}",
            self::HEADER."\n{\"type\":\"event\",\"length\":1}\n{}",
            self::HEADER."\n{\"type\":\"event\",\"length\":3}\n{}",
            self::HEADER."\n{\"type\":\"event\",\"length\":\"2\"}\n{}",
            self::ENVELOPE."{\"type\":\"event\"}\n{",
        ] as $invalid) {
            $this->sendEnvelope($invalid)->assertStatus(400)->assertContent('');
        }
        $this->sendEnvelope('not gzip', server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_unsupported_items_are_discarded_unless_filtering_is_explicitly_disabled(): void
    {
        Http::fake();
        $attachment = self::HEADER."\n{\"type\":\"attachment\",\"length\":3}\n\x00\xff\x00";
        $this->sendEnvelope($attachment)->assertNoContent();
        $this->sendEnvelope(self::HEADER."\n{\"type\":\"opaque\",\"content_type\":\"application/octet-stream\"}\n{\"data\":\"private\"}")->assertNoContent();
        foreach (['attachment', 'replay_event', 'replay_recording', 'replay_video', 'profile', 'profile_chunk'] as $type) {
            $this->sendEnvelope(self::HEADER."\n".json_encode(['type' => $type])."\n{\"data\":\"private\"}")->assertNoContent();
        }
        $this->sendEnvelope(self::HEADER."\n{\"type\":\"future\"}\nprivate")->assertNoContent();
        Http::assertNothingSent();

        config()->set('rustrak.privacy', false);
        $this->sendEnvelope($attachment)->assertOk();
        $this->assertSame($attachment, Http::recorded()->sole()[0]->body());
    }

    public function test_json_items_are_filtered_even_when_new_types_are_introduced(): void
    {
        Http::fake();
        $envelope = self::HEADER."\n{\"type\":\"future_binary\"}\n\x00\xff\n";
        $items = [
            'session' => ['sid' => 'abc', 'did' => 'private', 'attrs' => ['ip_address' => 'private']],
            'sessions' => ['aggregates' => [['started' => '2026-01-01', 'did' => 'private']]],
            'log' => ['items' => [['body' => 'Could not deliver to private@example.org', 'attributes' => ['user.email' => ['value' => 'private']]]]],
            'trace_metric' => ['items' => [['name' => 'memory', 'value' => 10, 'token' => 'private']]],
            'user_report' => ['name' => 'private', 'email' => 'private', 'comments' => 'Problem with form'],
            'feedback' => ['contexts' => ['feedback' => ['name' => 'private', 'contact_email' => 'private']]],
            'future_json' => ['message' => 'Hello private@example.org'],
        ];
        foreach ($items as $type => $item) {
            $envelope .= json_encode(['type' => $type])."\n".json_encode($item)."\n";
        }

        $this->sendEnvelope($envelope)->assertOk();

        $body = Http::recorded()->sole()[0]->body();
        $this->assertStringNotContainsString('private', $body);
        $this->assertStringNotContainsString('future_binary', $body);
        $lines = explode("\n", $body);
        foreach (array_keys($items) as $index => $type) {
            $this->assertSame($type, json_decode($lines[2 * $index + 1])->type);
        }
        $this->assertSame('Could not deliver to [email]', json_decode($lines[6])->items[0]->body);
    }

    public function test_it_bounds_inflated_and_rewritten_envelopes(): void
    {
        Http::fake();
        $large = str_repeat('x', 1_048_577);
        $this->sendEnvelope(gzencode($large), server: ['HTTP_CONTENT_ENCODING' => 'gzip'])->assertStatus(413);
        $this->sendEnvelope(self::HEADER."\n{\"type\":\"event\"}\n".json_encode(['message' => str_repeat('token=x ', 75000)]))
            ->assertStatus(413);
        Http::assertNothingSent();
    }
}
