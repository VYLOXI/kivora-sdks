<?php

namespace Kivora\Laravel\Testing;

use Closure;
use Kivora\Laravel\Http\RequestOptions;
use Kivora\Laravel\Kivora;
use PHPUnit\Framework\Assert;

/**
 * Returned by Kivora::fake(). Queue responses, then assert what your code sent.
 *
 *   $fake = Kivora::fake([ChatCompletion::fake('Hi')]);
 *   ...
 *   $fake->assertSent(fn ($path, $body) => $body['model'] === 'kivora:free');
 */
class KivoraFake extends Kivora
{
    private FakeTransport $fake;

    /**
     * @param  array<int, mixed>  $responses  ChatCompletion, array, string (chat text) or Throwable, used in order
     */
    public function __construct(array $responses = [])
    {
        $this->fake = new FakeTransport($responses);
        parent::__construct($this->fake);
    }

    /** Queue another response. */
    public function push(mixed $response): static
    {
        $this->fake->push($response);

        return $this;
    }

    /**
     * Requests sent so far.
     *
     * @return list<array{method: string, path: string, body: ?array<string, mixed>, options: RequestOptions, stream: bool}>
     */
    public function recorded(): array
    {
        return $this->fake->recorded;
    }

    /**
     * @param  (Closure(string, array<string, mixed>, RequestOptions, bool): bool)|null  $callback  path, body, options, streamed
     */
    public function assertSent(?Closure $callback = null, ?int $times = null): void
    {
        $n = 0;
        foreach ($this->fake->recorded as $r) {
            if ($callback === null || $callback($r['path'], $r['body'] ?? [], $r['options'], $r['stream'])) {
                $n++;
            }
        }
        if ($times === null) {
            Assert::assertGreaterThan(0, $n, 'The expected Kivora request was not sent.');
        } else {
            Assert::assertSame($times, $n, "Expected {$times} matching Kivora requests, found {$n}.");
        }
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->fake->recorded);
    }

    public function assertNothingSent(): void
    {
        Assert::assertEmpty($this->fake->recorded, 'Kivora requests were sent unexpectedly.');
    }
}
