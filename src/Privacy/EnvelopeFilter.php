<?php

namespace TheRealEdatta\Rustrak\Privacy;

use Illuminate\Contracts\Container\Container;
use stdClass;
use TheRealEdatta\Rustrak\Support\Warning;
use UnexpectedValueException;

final class EnvelopeFilter
{
    public function __construct(private readonly Container $container) {}

    public function filter(string $body, bool $fromBrowser = false): ?string
    {
        $enabled = config('rustrak.privacy', true);
        if ($enabled === false && ! $fromBrowser) {
            return $body;
        }
        if (! is_bool($enabled)) {
            Warning::InvalidPrivacy->log();
            $enabled = true;
        }

        $filter = $enabled ? $this->container->make(config('rustrak.privacy_filter', Redactor::class)) : null;
        $offset = 0;
        $header = $this->line($body, $offset);
        $metadata = $this->decode($header);
        $prefix = ($enabled ? $this->header($metadata) : $header)."\n";
        $items = '';

        while ($offset < strlen($body)) {
            $start = $offset;
            $item = $this->decode($this->line($body, $offset));
            $type = $item->type ?? null;
            if (! is_string($type) || ! preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $type)) {
                throw new UnexpectedValueException;
            }

            $raw = $this->payload($body, $offset, $item);

            // Only the server can report cron status, even when redaction is off.
            if ($fromBrowser && $type === 'check_in') {
                continue;
            }

            if (! $enabled) {
                $items .= substr($body, $start, $offset - $start);

                continue;
            }

            // These may contain arbitrary user content, even when encoded as JSON.
            if (preg_match('/^(attachment|replay|profile)/', $type)) {
                continue;
            }

            $contentType = $item->content_type ?? 'application/json';
            if (! is_string($contentType) || ! preg_match('~^application/(?:vnd\.sentry\.[a-z0-9._-]+\+)?json$~D', $contentType)) {
                continue;
            }

            $data = json_decode($raw, false, 64);
            if (! $data instanceof stdClass) {
                // Reject malformed reports, skip opaque items in otherwise valid envelopes.
                if (in_array($type, ['event', 'transaction', 'span', 'check_in', 'log', 'session', 'sessions'], true)) {
                    throw new UnexpectedValueException;
                }

                continue;
            }

            $payload = $filter($data, $type);
            if ($payload !== null) {
                $items .= $this->encodeItem($item, $payload);
            }
        }

        return $items === '' ? null : $prefix.$items;
    }

    private function encodeItem(stdClass $item, stdClass $payload): string
    {
        $json = $this->encode($payload);
        $metadata = ['type' => $item->type, 'length' => strlen($json)];

        // Rustrak uses the media type to distinguish v2 span batches from individual spans.
        if (isset($item->content_type)) {
            $metadata['content_type'] = $item->content_type;
        }
        if (isset($item->item_count) && is_array($payload->items ?? null)) {
            $metadata['item_count'] = count($payload->items);
        }

        return $this->encode($metadata)."\n".$json."\n";
    }

    private function header(stdClass $header): string
    {
        // Authentication comes from the configured receiver. Header trace data can contain user fields.
        $metadata = [];
        if (is_string($header->event_id ?? null) && preg_match('/^[a-f0-9]{32}$/iD', $header->event_id)) {
            $metadata['event_id'] = $header->event_id;
        }
        if (is_string($header->sent_at ?? null) && preg_match('/^[0-9T:Z.+-]{10,40}$/D', $header->sent_at)) {
            $metadata['sent_at'] = $header->sent_at;
        }

        return $this->encode((object) $metadata);
    }

    private function line(string $body, int &$offset): string
    {
        $start = $offset;
        $end = strpos($body, "\n", $start);
        $offset = $end === false ? strlen($body) : $end + 1;

        return substr($body, $start, $end === false ? null : $end - $start);
    }

    private function payload(string $body, int &$offset, stdClass $item): string
    {
        if (! property_exists($item, 'length')) {
            return $this->line($body, $offset);
        }

        $length = $item->length;
        if (! is_int($length) || $length < 0 || $length > strlen($body) - $offset) {
            throw new UnexpectedValueException;
        }

        $raw = substr($body, $offset, $length);
        $offset += $length;
        if ($offset < strlen($body) && $body[$offset++] !== "\n") {
            throw new UnexpectedValueException;
        }

        return $raw;
    }

    private function decode(string $json): stdClass
    {
        $data = json_decode($json, false, 64);
        if (! $data instanceof stdClass) {
            throw new UnexpectedValueException;
        }

        return $data;
    }

    private function encode(array|stdClass $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
