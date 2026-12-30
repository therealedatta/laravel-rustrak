<?php

namespace TheRealEdatta\Rustrak\Http\Controllers;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use TheRealEdatta\Rustrak\Privacy\EnvelopeFilter;
use TheRealEdatta\Rustrak\Support\Receiver;
use TheRealEdatta\Rustrak\Support\Warning;
use Throwable;
use UnexpectedValueException;

class EnvelopeController
{
    private const MAX_BYTES = 1_048_576;

    public function __construct(private readonly EnvelopeFilter $filter) {}

    public function __invoke(Request $request): Response
    {
        $endpoint = Receiver::endpoint();

        if (! $endpoint) {
            return response('', 404);
        }

        $encoding = strtolower($request->header('Content-Encoding', 'identity'));

        if (! in_array($encoding, ['identity', 'gzip'], true)) {
            return response('', 415);
        }

        $body = stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);

        if ($body === false || $body === '') {
            return response('', 400);
        }

        if (strlen($body) > self::MAX_BYTES) {
            return response('', 413);
        }

        $decoded = $encoding === 'gzip' ? @gzdecode($body, self::MAX_BYTES + 1) : $body;
        if ($decoded === false || $decoded === '') {
            return response('', 400);
        }
        if (strlen($decoded) > self::MAX_BYTES) {
            return response('', 413);
        }

        try {
            $filtered = $this->filter->filter($decoded, fromBrowser: true);
        } catch (Throwable $error) {
            Warning::FilterFailed->log();

            return response('', $error instanceof UnexpectedValueException ? 400 : 503);
        }

        if ($filtered === null) {
            return response('', 204);
        }
        if (strlen($filtered) > self::MAX_BYTES) {
            return response('', 413);
        }

        return $this->forward($endpoint, $encoding === 'gzip' ? gzencode($filtered) : $filtered, $encoding);
    }

    private function forward(string $endpoint, string $body, string $encoding): Response
    {
        try {
            $response = Http::connectTimeout(1)
                ->timeout(3)
                ->withoutRedirecting()
                ->withHeaders($encoding === 'gzip' ? ['Content-Encoding' => 'gzip'] : [])
                ->withBody($body, 'application/x-sentry-envelope')
                ->post($endpoint);
        } catch (ConnectionException|GuzzleException) {
            // Log a fixed message. Reporting the exception to the same receiver would cause another request.
            Warning::DeliveryFailed->log();

            return response('', 502);
        }

        Warning::checkDelivery($response->status());
        if ($response->redirect()) {
            return response('', 502);
        }

        $headers = [];

        foreach (['Retry-After', 'X-Sentry-Rate-Limits'] as $name) {
            if ($value = $response->header($name)) {
                $headers[$name] = $value;
            }
        }

        return response('', $response->status(), $headers);
    }
}
