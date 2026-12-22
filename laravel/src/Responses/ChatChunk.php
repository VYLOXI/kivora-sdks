<?php

namespace Kivora\Laravel\Responses;

use Kivora\Laravel\Exceptions\StreamException;

/** One streamed chunk. choices may be empty (the final usage chunk); that is normal. */
final class ChatChunk
{
    /**
     * @param  list<array{index: int, role: ?string, content: ?string, tool_calls: list<array<string, mixed>>, finish_reason: ?string}>  $choices
     */
    public function __construct(
        public readonly string $id,
        public readonly string $model,
        public readonly array $choices,
        public readonly ?Usage $usage = null,
        public readonly ?KivoraBlock $kivora = null,
    ) {}

    /** Text carried by this chunk ('' when none). */
    public function text(): string
    {
        return implode('', array_map(fn ($c) => $c['content'] ?? '', $this->choices));
    }

    /**
     * Parse one event payload. Returns null for [DONE].
     *
     * @throws StreamException
     */
    public static function parse(string $payload, ?string $requestId = null): ?self
    {
        $payload = trim($payload);
        if ($payload === '[DONE]') {
            return null;
        }
        $d = json_decode($payload, true);
        if (! is_array($d)) {
            throw new StreamException('Malformed stream event.', null, $requestId);
        }
        if (isset($d['error']) && is_array($d['error'])) {
            throw new StreamException((string) ($d['error']['message'] ?? 'Stream error'), $d['error']['code'] ?? null, $d['error']['request_id'] ?? $requestId);
        }
        $choices = [];
        foreach ($d['choices'] ?? [] as $c) {
            // PHP and JSON encode an empty object as []: a non object delta is empty.
            $delta = is_array($c['delta'] ?? null) && ! array_is_list($c['delta']) ? $c['delta'] : [];
            $choices[] = [
                'index' => (int) ($c['index'] ?? 0),
                'role' => $delta['role'] ?? null,
                'content' => isset($delta['content']) && is_string($delta['content']) ? $delta['content'] : null,
                'tool_calls' => $delta['tool_calls'] ?? [],
                'finish_reason' => $c['finish_reason'] ?? null,
            ];
        }

        return new self((string) ($d['id'] ?? ''), (string) ($d['model'] ?? ''), $choices, Usage::fromArray($d['usage'] ?? null), KivoraBlock::fromArray($d['kivora'] ?? null));
    }
}
