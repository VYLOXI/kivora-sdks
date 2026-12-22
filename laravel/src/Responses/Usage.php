<?php

namespace Kivora\Laravel\Responses;

final class Usage
{
    public function __construct(
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
        public readonly int $totalTokens = 0,
        public readonly ?int $cachedTokens = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $d
     */
    public static function fromArray(?array $d): ?self
    {
        if ($d === null) {
            return null;
        }

        return new self((int) ($d['prompt_tokens'] ?? 0), (int) ($d['completion_tokens'] ?? 0), (int) ($d['total_tokens'] ?? 0), $d['prompt_tokens_details']['cached_tokens'] ?? null);
    }
}
