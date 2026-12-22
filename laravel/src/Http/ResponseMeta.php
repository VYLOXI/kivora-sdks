<?php

namespace Kivora\Laravel\Http;

/** HTTP level facts about a response. */
final class ResponseMeta
{
    /**
     * @param  array<string, string>  $headers  lowercased
     */
    public function __construct(
        public readonly int $status = 200,
        public readonly ?string $requestId = null,
        public readonly int $attempts = 1,
        public readonly array $headers = [],
    ) {}

    public function rateLimitLimit(): ?int
    {
        $v = $this->headers['x-ratelimit-limit'] ?? $this->headers['x-ratelimit-limit-requests'] ?? null;

        return is_numeric($v) ? (int) $v : null;
    }

    public function rateLimitRemaining(): ?int
    {
        $v = $this->headers['x-ratelimit-remaining'] ?? $this->headers['x-ratelimit-remaining-requests'] ?? null;

        return is_numeric($v) ? (int) $v : null;
    }

    public function rateLimitResetSeconds(): ?float
    {
        $v = $this->headers['x-ratelimit-reset'] ?? $this->headers['x-ratelimit-reset-requests'] ?? null;

        return is_numeric($v) ? (float) $v : null;
    }
}
