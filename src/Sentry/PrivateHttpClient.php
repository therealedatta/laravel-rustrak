<?php

namespace TheRealEdatta\Rustrak\Sentry;

use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;
use TheRealEdatta\Rustrak\Privacy\EnvelopeFilter;
use TheRealEdatta\Rustrak\Support\Warning;
use Throwable;

final class PrivateHttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly EnvelopeFilter $filter,
    ) {}

    public function sendRequest(Request $request, Options $options): Response
    {
        try {
            $body = $this->filter->filter((string) $request->getStringBody());
        } catch (Throwable) {
            Warning::FilterFailed->log();

            return new Response(400, [], 'Rustrak privacy filter failed.');
        }

        if ($body === null) {
            return new Response(204, [], '');
        }

        $request->setStringBody($body);

        $response = $this->client->sendRequest($request, $options);

        Warning::checkDelivery($response->getStatusCode());

        return $response;
    }
}
