<?php

namespace Elcreator\aFina\Connections\OAuth\Hybrid;

use GuzzleHttp\Exception\TransferException;
use Hybridauth\HttpClient\HttpClientInterface;
use Hybridauth\HttpClient\Util;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

/**
 * hybridauth's HTTP client over the site's Illuminate HTTP client instead of its own cURL one: a bounded timeout,
 * redirects never followed (a token request is never sent on to another host) and nothing logged. A transport failure
 * is a client error without the URL or the request in it.
 */
final class IlluminateHttpClient implements HttpClientInterface
{
    private string|false $body = '';

    private int $status = 0;

    /** @var array<string, string> */
    private array $headers = [];

    private ?string $error = null;

    public function __construct(private readonly Factory $http, private readonly int $timeout = 20)
    {
    }

    public function request($uri, $method = 'GET', $parameters = [], $headers = [], $multipart = false)
    {
        $this->body = false;
        $this->status = 0;
        $this->headers = [];
        $this->error = null;
        $method = strtoupper((string) $method);
        $headers = Util::mergeHeaders(['Accept' => 'application/json'], (array) $headers);
        $request = $this->http->withHeaders($headers)->timeout($this->timeout)->connectTimeout(min($this->timeout, 10))->withoutRedirecting();

        try {
            $response = match ($method) {
                'GET' => $request->get((string) $uri, (array) $parameters),
                'POST' => Util::isJsonContentType($headers) ? $request->asJson()->post((string) $uri, (array) $parameters) : $request->asForm()->post((string) $uri, (array) $parameters),
                default => null,
            };
        } catch (ConnectionException|TransferException) {
            $this->error = 'The connection to the OAuth endpoint failed.';

            return false;
        }

        if ($response === null) {
            $this->error = 'Unsupported request method.';

            return false;
        }

        $this->status = $response->status();
        $this->body = $response->body();

        foreach ($response->headers() as $name => $values) {
            $this->headers[strtolower((string) $name)] = implode(', ', (array) $values);
        }

        return $this->body;
    }

    public function getResponseBody()
    {
        return $this->body;
    }

    public function getResponseHeader()
    {
        return $this->headers;
    }

    public function getResponseHttpCode()
    {
        return $this->status;
    }

    public function getResponseClientError()
    {
        return $this->error;
    }
}
