<?php

namespace Kivora\Laravel\Responses;

use Kivora\Laravel\Http\ResponseMeta;

final class ChatCompletion
{
    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly string $id,
        public readonly string $model,
        public readonly ?string $content,
        public readonly array $toolCalls,
        public readonly ?string $finishReason,
        public readonly ?Usage $usage = null,
        public readonly ?KivoraBlock $kivora = null,
        public readonly ResponseMeta $meta = new ResponseMeta,
        public readonly array $raw = [],
    ) {}

    /** The answer text ('' when the model only called tools). */
    public function text(): string
    {
        return $this->content ?? '';
    }

    public function requestId(): ?string
    {
        return $this->kivora?->requestId ?? $this->meta->requestId;
    }

    /** Exact charge in USD, when the API reports it. */
    public function costUsd(): ?float
    {
        return $this->kivora?->chargeUsd;
    }

    public function cached(): bool
    {
        return $this->kivora?->cached ?? false;
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }

    /**
     * The assistant message, ready to append to the history.
     *
     * @return array<string, mixed>
     */
    public function message(): array
    {
        $m = ['role' => 'assistant', 'content' => $this->content];
        if ($this->toolCalls !== []) {
            $m['tool_calls'] = array_map(fn (ToolCall $t) => $t->toArray(), $this->toolCalls);
        }

        return $m;
    }

    /**
     * Parse the answer as JSON (JSON mode).
     *
     * @return array<mixed>
     *
     * @throws \JsonException
     */
    public function json(): array
    {
        $data = json_decode($this->text(), true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : ['value' => $data];
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d, ?ResponseMeta $meta = null): self
    {
        $choice = $d['choices'][0] ?? [];
        $msg = $choice['message'] ?? [];

        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['model'] ?? ''),
            isset($msg['content']) && is_string($msg['content']) ? $msg['content'] : null,
            array_values(array_map(fn ($t) => ToolCall::fromArray($t), $msg['tool_calls'] ?? [])),
            $choice['finish_reason'] ?? null,
            Usage::fromArray($d['usage'] ?? null),
            KivoraBlock::fromArray($d['kivora'] ?? null),
            $meta ?? new ResponseMeta,
            $d,
        );
    }

    /**
     * Build a completion for tests.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    public static function fake(string $text = 'Hello from the fake.', array $toolCalls = [], float $costUsd = 0.0, string $model = 'fake-model'): self
    {
        return new self(
            'kivora-req_fake', $model, $toolCalls === [] ? $text : null, $toolCalls, $toolCalls === [] ? 'stop' : 'tool_calls',
            new Usage(10, 5, 15),
            new KivoraBlock('req_fake', $costUsd),
            new ResponseMeta(200, 'req_fake'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw !== [] ? $this->raw : [
            'id' => $this->id, 'object' => 'chat.completion', 'model' => $this->model,
            'choices' => [['index' => 0, 'message' => $this->message(), 'finish_reason' => $this->finishReason]],
            'usage' => ['prompt_tokens' => $this->usage?->promptTokens ?? 0, 'completion_tokens' => $this->usage?->completionTokens ?? 0, 'total_tokens' => $this->usage?->totalTokens ?? 0],
            'kivora' => ['request_id' => $this->kivora?->requestId, 'charge_usd' => (string) ($this->kivora?->chargeUsd ?? 0)],
        ];
    }
}
