<?php

namespace Kivora\Laravel\Responses;

/** The "kivora" block Kivora adds to responses: request id, exact charge, cache flag. */
final class KivoraBlock
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly ?string $requestId = null,
        public readonly ?float $chargeUsd = null,
        public readonly bool $cached = false,
        public readonly ?int $latencyMs = null,
        public readonly ?string $routingMode = null,
        public readonly array $raw = [],
    ) {}

    /**
     * @param  array<string, mixed>|null  $d
     */
    public static function fromArray(?array $d): ?self
    {
        if ($d === null) {
            return null;
        }

        return new self(
            $d['request_id'] ?? null,
            isset($d['charge_usd']) && is_numeric($d['charge_usd']) ? (float) $d['charge_usd'] : null,
            (bool) ($d['cached'] ?? false),
            isset($d['latency_ms']) ? (int) $d['latency_ms'] : null,
            $d['routing_mode'] ?? null,
            $d,
        );
    }
}
