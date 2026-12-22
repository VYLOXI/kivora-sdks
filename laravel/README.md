# kivora/laravel

Laravel SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a prepaid wallet.
Service provider, config, facade, queue job and middleware, and a `Kivora::fake()` for your tests.
Built on Laravel's own HTTP client. PHP 8.1+, Laravel 10, 11 and 12.

```bash
composer require kivora/laravel
php artisan vendor:publish --tag=kivora-config   # optional
```

```dotenv
KIVORA_API_KEY=kiv_live_...
# optional: KIVORA_BASE_URL, KIVORA_PROJECT, KIVORA_TIMEOUT=60, KIVORA_MAX_RETRIES=2
```

The package is auto discovered. Inject `Kivora\Laravel\Kivora` or use the `Kivora` facade.

## Quickstart

```php
use Kivora\Laravel\Facades\Kivora;

$reply = Kivora::chat()->create([
    'model' => 'kivora:free',
    'messages' => [['role' => 'user', 'content' => 'Say hello in three languages.']],
]);

$reply->text();       // the answer
$reply->costUsd();    // exact charge in USD
$reply->requestId();  // quote it to support
$reply->meta->rateLimitRemaining();
```

Parameters use the API's own field names (`max_tokens`, `response_format`, ...). The second argument takes
per request options: `['idempotency_key' => '...', 'project' => '...', 'timeout' => 30, 'max_retries' => 3]`.

## Streaming

```php
$stream = Kivora::chat()->stream(['model' => 'kivora:fast', 'messages' => $messages]);

return response()->stream(function () use ($stream) {
    foreach ($stream->text() as $piece) {
        echo $piece;
        flush();
    }
}, 200, ['X-Accel-Buffering' => 'no']);

$final = $stream->collect(); // usage and exact charge, after reading
```

The parser accepts the final chunk with an empty `choices` list and deltas sent as `[]`.

## Tool calling

```php
use Kivora\Laravel\Tool;

$weather = Tool::make('get_weather', 'Weather for a city',
    ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
    fn (array $args) => ['city' => $args['city'], 'temp_c' => 29]);

$run = Kivora::chat()->runTools(['model' => 'kivora:auto', 'messages' => $messages], [$weather]);
$run->text(); $run->totalCostUsd;
```

By hand: `$completion->toolCalls[0]->decode()`, then append `$completion->message()` and a `tool` message.

## Structured output

```php
$data = Kivora::chat()->json(['model' => 'kivora:auto', 'messages' => $messages]);                  // JSON mode
$data = Kivora::chat()->json(['model' => 'kivora:auto', 'messages' => $messages, 'schema' => $schema]); // JSON schema
```

## Routing and idempotency

```php
use Kivora\Laravel\Routing;

Kivora::chat()->create([
    'model' => 'deepseek-v3',
    'messages' => $messages,
    'routing' => Routing::strategy('cheapest')->withFallback()->withMaxPrice(1.0, 2.0),
], ['idempotency_key' => "order-{$order->id}-summary"]);
```

## Other endpoints

```php
Kivora::embeddings('EMBEDDING_MODEL_ID', ['a', 'b'])->vectors;
Kivora::images('IMAGE_MODEL_ID', 'A lighthouse at dawn', 1)->urls();
Kivora::models();     // id, inputPrice / outputPrice (USD per 1M tokens), supports('tools'), isFree()
Kivora::balance();    // spendable wallet balance in USD
Kivora::usage(30);    // requests, tokens, chargedUsd, byModel
```

## Queues

```php
use Kivora\Laravel\Jobs\ChatCompletionJob;

ChatCompletionJob::dispatch(
    ['model' => 'kivora:free', 'messages' => [['role' => 'user', 'content' => "Summarize: {$post->body}"]]],
    SaveSummary::class,          // invokable: __invoke(ChatCompletion $completion, array $context)
    ['post_id' => $post->id],
);
```

The job keeps one idempotency key across retries, so a retry after a timeout is not charged twice.
To use Kivora in your own jobs, add the middleware: it releases the job on rate limits and outages (waiting for
`Retry-After`) and fails it at once on errors a retry cannot fix (bad key, empty wallet, budget, bad request).

```php
public function middleware(): array
{
    return [new \Kivora\Laravel\Jobs\Middleware\HandlesKivoraErrors];
}
```

## Errors

Defaults: 2 retries, 60 s timeout, exponential backoff with jitter, `Retry-After` honoured. Billing errors,
`free_limit_reached` and idempotency conflicts are never retried.

```php
use Kivora\Laravel\Exceptions\{InsufficientBalanceException, RateLimitException, ApiException};

try {
    Kivora::chat()->create($params);
} catch (InsufficientBalanceException $e) {
    // add credit; $e->requestId
} catch (RateLimitException $e) {
    // $e->retryAfter()
} catch (ApiException $e) {
    // $e->status, $e->errorCode, $e->getMessage(), $e->requestId, $e->retryable
}
```

Classes: `AuthenticationException`, `InsufficientBalanceException`, `BudgetExceededException`,
`PermissionDeniedException`, `NotFoundException`, `BadRequestException`, `ConflictException`, `RateLimitException`,
`ServerException`, plus `ConnectionException`, `StreamException`, `MissingApiKeyException`; all extend `KivoraException`.

Every successful call also dispatches `Kivora\Laravel\Events\RequestCompleted` (endpoint, model, request id, cost),
handy to record spend. Turn it off with `KIVORA_EVENTS=false`.

## Testing

```php
use Kivora\Laravel\Facades\Kivora;
use Kivora\Laravel\Responses\ChatCompletion;

$fake = Kivora::fake([
    ChatCompletion::fake('A short summary.', costUsd: 0.001),
    'Second answer',                                    // a string is a chat answer
    ApiException::fromResponse(402, ['error' => ['code' => 'insufficient_balance', 'message' => 'Low']], []),
]);

$this->post('/summaries', ['post' => 1]);

$fake->assertSent(fn ($path, $body, $options) => $body['model'] === 'kivora:free');
$fake->assertSentCount(1);
$fake->assertNothingSent();
```

Fake streams are shaped like the real ones (empty delta, final usage chunk). You can also use `Http::fake()`:
requests go through Laravel's HTTP client.

## Development

```bash
composer install && composer test && composer lint
```

Tests replay `../fixtures` through `Http::fake()`. MIT licensed.
