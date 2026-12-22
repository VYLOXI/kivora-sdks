<?php

namespace Kivora\Laravel\Testing;

use Kivora\Laravel\Http\RequestOptions;
use Kivora\Laravel\Http\ResponseMeta;
use Kivora\Laravel\Http\Transport;
use Kivora\Laravel\Responses\ChatCompletion;
use Throwable;

/** A transport that records requests and replays queued responses. */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, path: string, body: ?array<string, mixed>, options: RequestOptions, stream: bool}> */
    public array $recorded = [];

    /**
     * @param  array<int, mixed>  $queue
     */
    public function __construct(private array $queue = []) {}

    public function push(mixed $response): void
    {
        $this->queue[] = $response;
    }

    public function request(string $method, string $path, ?array $body, RequestOptions $options): array
    {
        $this->recorded[] = compact('method', 'path', 'body', 'options') + ['stream' => false];
        $next = $this->next();

        return [$this->toArray($next, $path), new ResponseMeta(200, 'req_fake')];
    }

    public function stream(string $path, array $body, RequestOptions $options): array
    {
        $this->recorded[] = ['method' => 'POST', 'path' => $path, 'body' => $body, 'options' => $options, 'stream' => true];
        $c = $this->toCompletion($this->next());
        $lines = [];
        $emit = function (array $choices, array $extra = []) use (&$lines, $c): void {
            $lines[] = 'data: '.json_encode(['id' => $c->id, 'object' => 'chat.completion.chunk', 'model' => $c->model, 'choices' => $choices] + $extra);
            $lines[] = '';
        };
        $emit([['index' => 0, 'delta' => ['role' => 'assistant', 'content' => ''], 'finish_reason' => null]]);
        foreach (preg_split('/(?<=\s)/', $c->text(), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $emit([['index' => 0, 'delta' => ['content' => $piece], 'finish_reason' => null]]);
        }
        foreach ($c->toolCalls as $i => $t) {
            $emit([['index' => 0, 'delta' => ['tool_calls' => [['index' => $i, 'id' => $t->id, 'type' => 'function', 'function' => ['name' => $t->name, 'arguments' => $t->arguments]]]], 'finish_reason' => null]]);
        }
        // Same shape as the real API: an empty delta sent as [] and a final chunk with no choices.
        $emit([['index' => 0, 'delta' => [], 'finish_reason' => $c->finishReason ?? 'stop']]);
        $emit([], [
            'usage' => ['prompt_tokens' => $c->usage?->promptTokens ?? 0, 'completion_tokens' => $c->usage?->completionTokens ?? 0, 'total_tokens' => $c->usage?->totalTokens ?? 0],
            'kivora' => ['request_id' => $c->requestId(), 'charge_usd' => (string) ($c->costUsd() ?? 0)],
        ]);
        $lines[] = 'data: [DONE]';
        $lines[] = '';

        return [$lines, new ResponseMeta(200, 'req_fake')];
    }

    private function next(): mixed
    {
        $next = array_shift($this->queue);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    private function toCompletion(mixed $r): ChatCompletion
    {
        return match (true) {
            $r instanceof ChatCompletion => $r,
            is_string($r) => ChatCompletion::fake($r),
            is_array($r) => ChatCompletion::fromArray($r),
            default => ChatCompletion::fake('Fake response.'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(mixed $r, string $path): array
    {
        if (is_array($r)) {
            return $r;
        }
        if (str_starts_with($path, '/embeddings')) {
            return ['object' => 'list', 'data' => [['index' => 0, 'embedding' => [0.1, 0.2, 0.3]]], 'model' => 'fake-embed', 'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1]];
        }
        if (str_starts_with($path, '/images')) {
            return ['created' => 0, 'data' => [['url' => 'https://example.test/fake.png']]];
        }
        if (str_starts_with($path, '/models')) {
            return ['object' => 'list', 'data' => []];
        }
        if (str_starts_with($path, '/usage')) {
            return ['object' => 'usage', 'wallet' => ['available_usd' => 10.0, 'reserved_usd' => 0.0]];
        }

        return $this->toCompletion($r)->toArray();
    }
}
