<?php

namespace Kivora\Laravel\Responses;

final class Model
{
    /**
     * @param  array<string, bool>  $capabilities  streaming, tools, json_mode, reasoning, vision
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $category,
        public readonly ?int $contextLength,
        public readonly array $capabilities,
        public readonly float $inputPrice,
        public readonly float $outputPrice,
    ) {}

    /** True when both prices are zero. */
    public function isFree(): bool
    {
        return $this->inputPrice == 0.0 && $this->outputPrice == 0.0;
    }

    public function supports(string $capability): bool
    {
        return (bool) ($this->capabilities[$capability] ?? false);
    }

    /** USD cost at the listed price (prices are USD per million tokens). */
    public function estimateCost(int $inputTokens, int $outputTokens): float
    {
        return ($inputTokens * $this->inputPrice + $outputTokens * $this->outputPrice) / 1_000_000;
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d): self
    {
        return new self(
            (string) $d['id'], $d['name'] ?? null, $d['category'] ?? null, isset($d['context_length']) ? (int) $d['context_length'] : null,
            $d['capabilities'] ?? [], (float) ($d['pricing']['input'] ?? 0), (float) ($d['pricing']['output'] ?? 0),
        );
    }
}
