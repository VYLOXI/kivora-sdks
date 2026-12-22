<?php

namespace Kivora\Laravel\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Kivora\Laravel\Jobs\Middleware\HandlesKivoraErrors;
use Kivora\Laravel\Kivora;

/**
 * Run a chat completion on a queue worker and hand the answer to an invokable handler class.
 *
 *   ChatCompletionJob::dispatch(['model' => 'kivora:free', 'messages' => [...]], SaveSummary::class, ['post_id' => 7]);
 *
 * The handler is resolved from the container and called as $handler(ChatCompletion $completion, array $context).
 * One idempotency key is created when the job is built and reused by every retry, so a retry after a timeout
 * is never charged twice.
 */
class ChatCompletionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public string $idempotencyKey;

    /**
     * @param  array<string, mixed>  $params
     * @param  class-string  $handler
     * @param  array<string, mixed>  $context
     */
    public function __construct(public array $params, public string $handler, public array $context = [], ?string $idempotencyKey = null)
    {
        $this->idempotencyKey = $idempotencyKey ?? (string) Str::uuid();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HandlesKivoraErrors];
    }

    public function handle(Kivora $kivora): void
    {
        $completion = $kivora->chat()->create($this->params, ['idempotency_key' => $this->idempotencyKey]);
        (app($this->handler))($completion, $this->context);
    }
}
