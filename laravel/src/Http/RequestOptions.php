<?php

namespace Kivora\Laravel\Http;

/** Per request overrides. */
final class RequestOptions
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $project = null,
        public readonly ?float $timeout = null,
        public readonly ?int $maxRetries = null,
        public readonly array $headers = [],
    ) {}

    /**
     * @param  array<string, mixed>|self  $o  keys: idempotency_key, project, timeout, max_retries, headers
     */
    public static function from(array|self $o): self
    {
        if ($o instanceof self) {
            return $o;
        }

        return new self($o['idempotency_key'] ?? null, $o['project'] ?? null, $o['timeout'] ?? null, $o['max_retries'] ?? null, $o['headers'] ?? []);
    }
}
