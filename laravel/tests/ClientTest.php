<?php

namespace Kivora\Laravel\Tests;

use Illuminate\Support\Facades\Http;
use Kivora\Laravel\Events\RequestCompleted;
use Kivora\Laravel\Exceptions\ApiException;
use Kivora\Laravel\Exceptions\AuthenticationException;
use Kivora\Laravel\Exceptions\BadRequestException;
use Kivora\Laravel\Exceptions\ConflictException;
use Kivora\Laravel\Exceptions\InsufficientBalanceException;
use Kivora\Laravel\Exceptions\KivoraException;
use Kivora\Laravel\Exceptions\MissingApiKeyException;
use Kivora\Laravel\Exceptions\RateLimitException;
use Kivora\Laravel\Exceptions\ServerException;
use Kivora\Laravel\Facades\Kivora;
use Kivora\Laravel\Http\Transport;
use Kivora\Laravel\Kivora as Client;
use Kivora\Laravel\Routing;
use Kivora\Laravel\Tool;
use PHPUnit\Framework\Attributes\DataProvider;

class ClientTest extends TestCase
{
    private const MSGS = [['role' => 'user', 'content' => 'Say hello in three languages.']];

    public function test_success_with_metadata(): void
    {
        Http::fake(['*' => $this->reply('chat_ok.json')]);

        $r = Kivora::chat()->create(['model' => 'kivora:free', 'messages' => self::MSGS, 'max_tokens' => 50]);

        $this->assertSame('Hello, Bonjour, Hola.', $r->text());
        $this->assertEqualsWithDelta(0.000041, $r->costUsd(), 1e-12);
        $this->assertSame('req_8f2c', $r->requestId());
        $this->assertSame(60, $r->meta->rateLimitLimit());
        $this->assertSame(59, $r->meta->rateLimitRemaining());
        $this->assertSame(23, $r->usage->totalTokens);

        $req = $this->sent()[0];
        $this->assertSame('https://kivora.test/v1/chat/completions', $req->url());
        $this->assertSame('Bearer kiv_live_test', $req->header('Authorization')[0]);
        $this->assertSame(50, $req->data()['max_tokens']);
        $this->assertArrayNotHasKey('temperature', $req->data());
        $this->assertStringStartsWith('kivora-laravel/', $req->header('User-Agent')[0]);
    }

    public function test_routing_idempotency_and_project(): void
    {
        Http::fake(['*' => $this->reply('chat_ok.json')]);

        Kivora::chat()->create(
            ['model' => 'deepseek-v3', 'messages' => self::MSGS, 'routing' => Routing::strategy('cheapest')->withFallback()->withMaxPrice(1, 2)],
            ['idempotency_key' => 'order-1', 'project' => 'proj_1'],
        );

        $req = $this->sent()[0];
        $this->assertEquals(['strategy' => 'cheapest', 'fallback' => true, 'max_price' => ['input' => 1, 'output' => 2]], $req->data()['routing']);
        $this->assertSame('order-1', $req->header('Idempotency-Key')[0]);
        $this->assertSame('proj_1', $req->header('X-Kivora-Project')[0]);
    }

    public function test_streaming_survives_empty_delta_and_empty_choices(): void
    {
        Http::fake(['*' => $this->reply('chat_stream.sse')]);

        $stream = Kivora::chat()->stream(['model' => 'kivora:fast', 'messages' => self::MSGS]);
        $text = '';
        foreach ($stream->text() as $piece) {
            $text .= $piece;
        }
        $final = $stream->collect();

        $this->assertSame('Hello', $text);
        $this->assertSame('Hello', $final->text());
        $this->assertSame('stop', $final->finishReason);
        $this->assertSame(7, $final->usage->totalTokens);
        $this->assertEqualsWithDelta(0.000012, $final->costUsd(), 1e-12);
        $this->assertTrue($this->sent()[0]->data()['stream']);
    }

    public function test_streamed_tool_call_is_assembled(): void
    {
        Http::fake(['*' => $this->reply('chat_stream_tool.sse')]);

        $final = Kivora::chat()->stream(['model' => 'deepseek-v3', 'messages' => self::MSGS])->collect();

        $this->assertSame('get_weather', $final->toolCalls[0]->name);
        $this->assertSame(['city' => 'Douala'], $final->toolCalls[0]->decode());
        $this->assertSame('tool_calls', $final->finishReason);
    }

    public function test_tool_loop(): void
    {
        Http::fake(['*' => Http::sequence()->push($this->fixture('chat_tool_call.json'), 200, ['X-Kivora-Request-ID' => 'a'])->push($this->fixture('chat_tool_final.json'), 200)]);

        $weather = Tool::make('get_weather', 'Weather for a city', ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            fn (array $a) => ['city' => $a['city'], 'temp_c' => 29]);
        $run = Kivora::chat()->runTools(['model' => 'kivora:auto', 'messages' => self::MSGS], [$weather]);

        $this->assertSame('It is 29 C and cloudy in Douala.', $run->text());
        $this->assertSame(2, $run->rounds);
        $this->assertEqualsWithDelta(0.00008, $run->totalCostUsd, 1e-12);
        [$first, $second] = $this->sent();
        $this->assertSame('get_weather', $first->data()['tools'][0]['function']['name']);
        $last = end($second->data()['messages']);
        $this->assertSame('tool', $last['role']);
        $this->assertSame('call_1', $last['tool_call_id']);
        $this->assertStringContainsString('29', $last['content']);
    }

    public function test_json_mode_and_cached_flag(): void
    {
        Http::fake(['*' => $this->reply('chat_json.json')]);

        $data = Kivora::chat()->json(['model' => 'kivora:auto', 'messages' => self::MSGS]);

        $this->assertSame('Paris', $data['city']);
        $this->assertSame(['type' => 'json_object'], $this->sent()[0]->data()['response_format']);
        $this->assertTrue(Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS])->cached());
    }

    public function test_retries_429_honouring_retry_after(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->fixture('error_429.json'), 429, ['Retry-After' => '0'])
            ->push($this->fixture('chat_ok.json'), 200)]);

        $r = Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS]);

        $this->assertSame(2, $r->meta->attempts);
        $this->assertCount(2, $this->sent());
    }

    public function test_retries_503_twice_then_succeeds(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->fixture('error_503.json'), 503, ['Retry-After' => '0'])
            ->push($this->fixture('error_503.json'), 503, ['Retry-After' => '0'])
            ->push($this->fixture('chat_ok.json'), 200)]);

        $this->assertSame(3, Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS])->meta->attempts);
    }

    public function test_retries_exhausted_raise_server_exception(): void
    {
        Http::fake(['*' => $this->reply('error_503.json', 503, ['Retry-After' => '0'])]);

        try {
            Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS]);
            $this->fail('expected an exception');
        } catch (ServerException $e) {
            $this->assertSame('req_e503', $e->requestId);
            $this->assertTrue($e->retryable);
        }
        $this->assertCount(3, $this->sent());
    }

    public function test_rate_limit_exception_exposes_retry_after(): void
    {
        Http::fake(['*' => $this->reply('error_429.json', 429, ['Retry-After' => '0'])]);

        try {
            Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS]);
            $this->fail('expected an exception');
        } catch (RateLimitException $e) {
            $this->assertSame(0.0, $e->retryAfter());
        }
    }

    public static function errorCases(): array
    {
        return [
            [401, 'error_401.json', AuthenticationException::class, 'invalid_api_key'],
            [400, 'error_400.json', BadRequestException::class, 'invalid_request'],
            [402, 'error_402.json', InsufficientBalanceException::class, 'insufficient_balance'],
            [409, 'error_409.json', ConflictException::class, 'idempotency_conflict'],
        ];
    }

    #[DataProvider('errorCases')]
    public function test_typed_errors_are_not_retried(int $status, string $fixture, string $class, string $code): void
    {
        Http::fake(['*' => $this->reply($fixture, $status)]);

        try {
            Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS]);
            $this->fail('expected an exception');
        } catch (ApiException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertInstanceOf(KivoraException::class, $e);
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($status, $e->status);
            $this->assertNotNull($e->requestId);
        }
        $this->assertCount(1, $this->sent());
    }

    public function test_insufficient_balance_message(): void
    {
        Http::fake(['*' => $this->reply('error_402.json', 402)]);

        $this->expectException(InsufficientBalanceException::class);
        $this->expectExceptionMessage('wallet balance is too low');
        Kivora::chat()->create(['model' => 'deepseek-v3', 'messages' => self::MSGS]);
    }

    public function test_models_usage_embeddings_images_account(): void
    {
        Http::fake([
            '*/models*' => $this->reply('models.json'),
            '*/usage*' => $this->reply('usage.json'),
            '*/embeddings' => $this->reply('embeddings.json'),
            '*/images/generations' => $this->reply('images.json'),
            '*/me' => $this->reply('me.json'),
        ]);

        $models = Kivora::models('language');
        $this->assertSame(['deepseek-v3', 'free-model'], array_map(fn ($m) => $m->id, $models));
        $this->assertTrue($models[0]->supports('tools'));
        $this->assertSame(0.4, $models[0]->inputPrice);
        $this->assertTrue($models[1]->isFree());
        $this->assertEqualsWithDelta(1.5, $models[0]->estimateCost(1_000_000, 1_000_000), 1e-9);

        $u = Kivora::usage(7);
        $this->assertSame(18.5, $u->balanceUsd());
        $this->assertSame(1840, $u->requests);
        $this->assertSame(18.5, Kivora::balance());

        $e = Kivora::embeddings('embed-1', ['a', 'b']);
        $this->assertSame([1.0, 0.0, -1.0], $e->vectors[1]);
        $this->assertEqualsWithDelta(1e-6, $e->costUsd(), 1e-12);

        $i = Kivora::images('img-1', 'a lighthouse', 1);
        $this->assertStringEndsWith('img1.png', $i->urls()[0]);
        $this->assertEqualsWithDelta(0.04, $i->costUsd(), 1e-12);

        $this->assertSame('Acme', Kivora::account()['organization']);
    }

    public function test_request_completed_event_is_dispatched(): void
    {
        Http::fake(['*' => $this->reply('chat_ok.json')]);
        $seen = [];
        $this->app['events']->listen(RequestCompleted::class, function ($e) use (&$seen) {
            $seen[] = [$e->endpoint, $e->requestId, $e->costUsd];
        });

        Kivora::chat()->create(['model' => 'm', 'messages' => self::MSGS]);

        $this->assertSame([['chat', 'req_8f2c', 0.000041]], $seen);
    }

    public function test_missing_api_key(): void
    {
        $this->app['config']->set('kivora.api_key', null);
        $this->app->forgetInstance(Client::class);
        $this->app->forgetInstance(Transport::class);

        $this->expectException(MissingApiKeyException::class);
        $this->app->make(Client::class);
    }
}
