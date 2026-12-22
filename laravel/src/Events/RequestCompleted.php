<?php

namespace Kivora\Laravel\Events;

use Kivora\Laravel\Http\ResponseMeta;

/** Dispatched after a successful call, so apps can record spend. */
final class RequestCompleted
{
    public function __construct(
        public readonly string $endpoint,
        public readonly ?string $model,
        public readonly ?string $requestId,
        public readonly ?float $costUsd,
        public readonly ResponseMeta $meta,
    ) {}
}
