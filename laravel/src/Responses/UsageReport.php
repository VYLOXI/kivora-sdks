<?php

namespace Kivora\Laravel\Responses;

final class UsageReport
{
    /**
     * @param  list<array{model: string, requests: int, charge_micro: int}>  $byModel
     */
    public function __construct(
        public readonly int $periodDays,
        public readonly int $requests,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly float $chargedUsd,
        public readonly float $availableUsd,
        public readonly float $reservedUsd,
        public readonly array $byModel,
    ) {}

    /** Spendable wallet balance in USD. */
    public function balanceUsd(): float
    {
        return $this->availableUsd;
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d): self
    {
        return new self(
            (int) ($d['period_days'] ?? 0), (int) ($d['requests'] ?? 0), (int) ($d['input_tokens'] ?? 0), (int) ($d['output_tokens'] ?? 0),
            (float) ($d['charged_usd'] ?? 0), (float) ($d['wallet']['available_usd'] ?? 0), (float) ($d['wallet']['reserved_usd'] ?? 0), $d['by_model'] ?? [],
        );
    }
}
