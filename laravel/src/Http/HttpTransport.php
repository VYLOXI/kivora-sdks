<?php

namespace Kivora\Laravel\Http;

use Closure;
use Illuminate\Http\Client\ConnectionException as LaravelConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Kivora\Laravel\Exceptions\ApiException;
use Kivora\Laravel\Exceptions\ConnectionException;

/** Talks to the API through Laravel's HTTP client, so Http::fake() works too. */
final class HttpTransport implements Transport
{
    public const VERSION = '0.1.0';

    private Closure $sleep;

    public function __construct(
        private readonly Factory|Closure $http,
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly float $timeout = 60.0,
        private readonly int $maxRetries = 2,
        private readonly ?string $project = null,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
    }

    public function request(string $method, string $path, ?array $body, RequestOptions $options): array
    {
        [$response, $attempts] = $this->send($method, $path, $body, $options, false);
        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new ApiException('The API answered with something that is not JSON.', $response->status(), body: $response->body());
        }

        return [$decoded, $this->meta($response, $attempts)];
    }

    public function stream(string $path, array $body, RequestOptions $options): array
    {
        [$response, $attempts] = $this->send('POST', $path, $body, $options, true);
        $psr = $response->toPsrResponse()->getBody();
        $lines = (function () use ($psr) {
            $buffer = '';
            while (! $psr->eof()) {
                $chunk = $psr->read(8192);
                if ($chunk === '') {
                    continue;
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    yield substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                }
            }
            if ($buffer !== '') {
                yield $buffer;
            }
        })();

        return [$lines, $this->meta($response, $attempts)];
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array{0: Response, 1: int}
     */
    private function send(string $method, string $path, ?array $body, RequestOptions $o, bool $stream): array
    {
        $retries = $o->maxRetries ?? $this->maxRetries;
        $headers = ['Authorization' => 'Bearer '.$this->apiKey, 'User-Agent' => 'kivora-laravel/'.self::VERSION, 'Accept' => $stream ? 'text/event-stream' : 'application/json'];
        $project = $o->project ?? $this->project;
        if ($project) {
            $headers['X-Kivora-Project'] = $project;
        }
        if ($o->idempotencyKey) {
            $headers['Idempotency-Key'] = $o->idempotencyKey;
        }
        $headers = array_merge($headers, $o->headers);

        for ($attempt = 0; ; $attempt++) {
            try {
                /** @var PendingRequest $req */
                $http = $this->http instanceof Closure ? ($this->http)() : $this->http;
                $req = $http->withHeaders($headers)->timeout((int) ceil($o->timeout ?? $this->timeout))->withOptions($stream ? ['stream' => true] : []);
                $url = rtrim($this->baseUrl, '/').$path;
                $response = $method === 'GET' ? $req->get($url) : $req->asJson()->send($method, $url, ['json' => $body ?? new \stdClass]);
            } catch (LaravelConnectionException $e) {
                if ($attempt < $retries) {
                    ($this->sleep)($this->backoff($attempt, null));

                    continue;
                }
                throw new ConnectionException('Connection error: '.$e->getMessage(), 0, $e);
            }

            if ($response->successful()) {
                return [$response, $attempt + 1];
            }

            $error = ApiException::fromResponse($response->status(), $response->json() ?? $response->body(), $this->headers($response));
            if ($attempt < $retries && $error->shouldRetry()) {
                ($this->sleep)($this->backoff($attempt, $error->retryAfter()));

                continue;
            }
            throw $error;
        }
    }

    private function backoff(int $attempt, ?float $retryAfter): float
    {
        if ($retryAfter !== null) {
            return min($retryAfter, 30.0);
        }

        return min(0.5 * (2 ** $attempt), 8.0) * (0.75 + mt_rand() / mt_getrandmax() * 0.5);
    }

    /**
     * @return array<string, string>
     */
    private function headers(Response $r): array
    {
        $out = [];
        foreach ($r->headers() as $name => $values) {
            $out[strtolower($name)] = is_array($values) ? (string) end($values) : (string) $values;
        }

        return $out;
    }

    private function meta(Response $r, int $attempts): ResponseMeta
    {
        $h = $this->headers($r);

        return new ResponseMeta($r->status(), $h['x-kivora-request-id'] ?? null, $attempts, $h);
    }
}
