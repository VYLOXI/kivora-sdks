<?php

namespace Kivora\Laravel\Exceptions;

/** An error answer from the API. Use errorCode in programs and quote requestId to support. */
class ApiException extends KivoraException
{
    /**
     * @param  array<string, string>  $headers  lowercased response headers
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorType = null,
        public readonly ?string $requestId = null,
        public readonly ?bool $retryable = null,
        public readonly mixed $body = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    /** Seconds from the Retry-After header. */
    public function retryAfter(): ?float
    {
        $v = $this->headers['retry-after'] ?? null;

        return is_numeric($v) ? max(0.0, (float) $v) : null;
    }

    public function shouldRetry(): bool
    {
        if (in_array($this->errorCode, ['free_limit_reached', 'insufficient_balance', 'budget_exceeded', 'idempotency_conflict'], true)) {
            return false;
        }
        if ($this->retryable !== null) {
            return $this->retryable;
        }

        return in_array($this->status, [408, 429, 500, 502, 503, 504], true);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function fromResponse(int $status, mixed $body, array $headers): self
    {
        $e = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $message = is_string($e['message'] ?? null) ? $e['message'] : (is_string($body) && $body !== '' ? $body : "HTTP {$status}");
        $code = is_string($e['code'] ?? null) ? $e['code'] : null;
        $args = [
            $message, $status, $code, is_string($e['type'] ?? null) ? $e['type'] : null,
            (is_string($e['request_id'] ?? null) ? $e['request_id'] : null) ?? ($headers['x-kivora-request-id'] ?? null),
            is_bool($e['retryable'] ?? null) ? $e['retryable'] : null, $body, $headers,
        ];

        return match (true) {
            $status === 400 => new BadRequestException(...$args),
            $status === 401 => new AuthenticationException(...$args),
            $status === 402 && $code === 'insufficient_balance' => new InsufficientBalanceException(...$args),
            $status === 402 => new BudgetExceededException(...$args),
            $status === 403 => new PermissionDeniedException(...$args),
            $status === 404 => new NotFoundException(...$args),
            $status === 409 => new ConflictException(...$args),
            $status === 429 => new RateLimitException(...$args),
            $status >= 500 => new ServerException(...$args),
            default => new self(...$args),
        };
    }
}
