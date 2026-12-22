<?php

namespace Kivora\Laravel\Tests;

use Illuminate\Support\Facades\Http;
use Kivora\Laravel\Exceptions\ApiException;
use Kivora\Laravel\Exceptions\InsufficientBalanceException;
use Kivora\Laravel\Exceptions\RateLimitException;
use Kivora\Laravel\Facades\Kivora;
use Kivora\Laravel\Jobs\ChatCompletionJob;
use Kivora\Laravel\Jobs\Middleware\HandlesKivoraErrors;
use Kivora\Laravel\Responses\ChatCompletion;
use Kivora\Laravel\Responses\ToolCall;
use Kivora\Laravel\Tool;

class Summarize
{
    public static array $got = [];

    public function __invoke(ChatCompletion $c, array $context): void
    {
        self::$got = [$c->text(), $context];
    }
}

class FakeAndJobTest extends TestCase
{
    public function test_fake_returns_queued_responses_and_records_requests(): void
    {
        $fake = Kivora::fake([ChatCompletion::fake('First'), 'Second']);

        $a = Kivora::chat()->create(['model' => 'kivora:free', 'messages' => [['role' => 'user', 'content' => 'hi']]]);
        $b = Kivora::chat()->create(['model' => 'kivora:free', 'messages' => [['role' => 'user', 'content' => 'again']]]);

        $this->assertSame('First', $a->text());
        $this->assertSame('Second', $b->text());
        $fake->assertSentCount(2);
        $fake->assertSent(fn ($path, $body) => $path === '/chat/completions' && $body['messages'][0]['content'] === 'again');
        $fake->assertSent(null, 2);
    }

    public function test_fake_nothing_sent_and_no_real_http(): void
    {
        Http::fake();
        $fake = Kivora::fake();

        $fake->assertNothingSent();
        Kivora::chat()->create(['model' => 'm', 'messages' => []]);
        Http::assertNothingSent();
        $fake->assertSentCount(1);
    }

    public function test_fake_can_throw_errors(): void
    {
        Kivora::fake([ApiException::fromResponse(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'Low', 'request_id' => 'r1']], [])]);

        $this->expectException(InsufficientBalanceException::class);
        Kivora::chat()->create(['model' => 'm', 'messages' => []]);
    }

    public function test_fake_streams_like_the_real_api(): void
    {
        Kivora::fake([ChatCompletion::fake('Hello brave new world', costUsd: 0.5)]);

        $stream = Kivora::chat()->stream(['model' => 'm', 'messages' => []]);
        $parts = iterator_to_array($stream->text(), false);
        $final = $stream->collect();

        $this->assertSame('Hello brave new world', implode('', $parts));
        $this->assertGreaterThan(1, count($parts));
        $this->assertSame(0.5, $final->costUsd());
    }

    public function test_fake_tool_calls_work_with_run_tools(): void
    {
        $call = new ToolCall('c1', 'get_weather', '{"city":"Douala"}');
        Kivora::fake([ChatCompletion::fake(toolCalls: [$call]), 'Sunny in Douala.']);

        $tool = Tool::make('get_weather', 'w', ['type' => 'object'], fn ($a) => ['sky' => 'sunny', 'city' => $a['city']]);
        $run = Kivora::chat()->runTools(['model' => 'm', 'messages' => [['role' => 'user', 'content' => 'weather?']]], [$tool]);

        $this->assertSame('Sunny in Douala.', $run->text());
        $this->assertSame(2, $run->rounds);
    }

    public function test_queued_job_calls_the_handler_with_a_stable_idempotency_key(): void
    {
        $fake = Kivora::fake([ChatCompletion::fake('A summary.')]);

        $job = new ChatCompletionJob(['model' => 'kivora:free', 'messages' => [['role' => 'user', 'content' => 'Summarize']]], Summarize::class, ['post_id' => 7]);
        $job->handle($fake);

        $this->assertSame(['A summary.', ['post_id' => 7]], Summarize::$got);
        $fake->assertSent(fn ($path, $body, $options) => $options->idempotencyKey === $job->idempotencyKey);
        $this->assertSame($job->idempotencyKey, unserialize(serialize($job))->idempotencyKey);
    }

    public function test_job_middleware_releases_on_rate_limit_and_fails_on_empty_wallet(): void
    {
        $mw = new HandlesKivoraErrors;
        $job = new class
        {
            public ?int $released = null;

            public ?\Throwable $failed = null;

            public function attempts(): int
            {
                return 1;
            }

            public function release(int $delay): void
            {
                $this->released = $delay;
            }

            public function fail(\Throwable $e): void
            {
                $this->failed = $e;
            }
        };

        $rate = ApiException::fromResponse(429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'x']], ['retry-after' => '7']);
        $this->assertInstanceOf(RateLimitException::class, $rate);
        $mw->handle($job, fn () => throw $rate);
        $this->assertSame(7, $job->released);
        $this->assertNull($job->failed);

        $job->released = null;
        $poor = ApiException::fromResponse(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'Low']], []);
        $mw->handle($job, fn () => throw $poor);
        $this->assertNull($job->released);
        $this->assertSame($poor, $job->failed);
    }
}
