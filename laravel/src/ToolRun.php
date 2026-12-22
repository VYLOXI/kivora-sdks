<?php

namespace Kivora\Laravel;

use Kivora\Laravel\Responses\ChatCompletion;

/** Result of Chat::runTools(). */
final class ToolRun
{
    /**
     * @param  list<array<string, mixed>>  $messages
     */
    public function __construct(
        public readonly ChatCompletion $completion,
        public readonly array $messages,
        public readonly int $rounds,
        public readonly float $totalCostUsd,
    ) {}

    public function text(): string
    {
        return $this->completion->text();
    }
}
