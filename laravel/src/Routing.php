<?php

namespace Kivora\Laravel;

/** The Kivora routing object: strategy, fallback, price ceiling. */
final class Routing
{
    /**
     * @param  array{input?: float, output?: float}|null  $maxPrice  USD per million tokens
     * @param  list<string>|null  $require
     */
    public function __construct(
        public readonly ?string $strategy = null,
        public readonly ?bool $fallback = null,
        public readonly ?array $maxPrice = null,
        public readonly ?array $require = null,
        public readonly ?string $region = null,
    ) {}

    /** auto, cheapest, fastest, balanced or quality. */
    public static function strategy(string $strategy): self
    {
        return new self(strategy: $strategy);
    }

    public function withFallback(bool $on = true): self
    {
        return new self($this->strategy, $on, $this->maxPrice, $this->require, $this->region);
    }

    public function withMaxPrice(float $input, float $output): self
    {
        return new self($this->strategy, $this->fallback, ['input' => $input, 'output' => $output], $this->require, $this->region);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'strategy' => $this->strategy, 'fallback' => $this->fallback, 'max_price' => $this->maxPrice,
            'require' => $this->require, 'region' => $this->region,
        ], fn ($v) => $v !== null);
    }
}
