<?php

namespace Kivora\Laravel;

use Illuminate\Contracts\Events\Dispatcher;
use Kivora\Laravel\Events\RequestCompleted;
use Kivora\Laravel\Http\RequestOptions;
use Kivora\Laravel\Http\Transport;
use Kivora\Laravel\Responses\EmbeddingResponse;
use Kivora\Laravel\Responses\ImageResponse;
use Kivora\Laravel\Responses\Model;
use Kivora\Laravel\Responses\UsageReport;

/**
 * The Kivora client. Resolve it from the container, inject it, or use the Kivora facade.
 */
class Kivora
{
    public function __construct(protected Transport $transport, protected ?Dispatcher $events = null) {}

    /** Chat completions: create(), stream(), json(), runTools(). */
    public function chat(): Chat
    {
        return new Chat($this);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function embeddings(string $model, string|array $input, array|RequestOptions $options = []): EmbeddingResponse
    {
        [$d, $meta] = $this->transport->request('POST', '/embeddings', ['model' => $model, 'input' => $input], RequestOptions::from($options));
        $out = EmbeddingResponse::fromArray($d, $meta);
        $this->completed('embeddings', $model, $out->kivora?->requestId ?? $meta->requestId, $out->costUsd(), $meta);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function images(string $model, string $prompt, ?int $n = null, array|RequestOptions $options = []): ImageResponse
    {
        $body = ['model' => $model, 'prompt' => $prompt] + ($n !== null ? ['n' => $n] : []);
        [$d, $meta] = $this->transport->request('POST', '/images/generations', $body, RequestOptions::from($options));
        $out = ImageResponse::fromArray($d, $meta);
        $this->completed('images', $model, $out->kivora?->requestId ?? $meta->requestId, $out->costUsd(), $meta);

        return $out;
    }

    /**
     * Models with context length, capabilities and USD per million token prices.
     *
     * @return list<Model>
     */
    public function models(?string $category = null): array
    {
        [$d] = $this->transport->request('GET', '/models'.($category ? '?category='.urlencode($category) : ''), null, new RequestOptions);

        return array_values(array_map(fn ($m) => Model::fromArray($m), $d['data'] ?? []));
    }

    public function model(string $id): Model
    {
        [$d] = $this->transport->request('GET', '/models/'.$id, null, new RequestOptions);

        return Model::fromArray($d);
    }

    /** Usage totals and wallet for the last days (max 90). */
    public function usage(int $days = 30): UsageReport
    {
        [$d] = $this->transport->request('GET', '/usage?days='.$days, null, new RequestOptions);

        return UsageReport::fromArray($d);
    }

    /** Spendable wallet balance in USD. */
    public function balance(): float
    {
        return $this->usage(1)->balanceUsd();
    }

    /**
     * @return array<string, mixed>
     */
    public function account(): array
    {
        return $this->transport->request('GET', '/me', null, new RequestOptions)[0];
    }

    /** @internal */
    public function transport(): Transport
    {
        return $this->transport;
    }

    /** @internal */
    public function completed(string $endpoint, ?string $model, ?string $requestId, ?float $cost, Http\ResponseMeta $meta): void
    {
        if ($this->events !== null) {
            $this->events->dispatch(new RequestCompleted($endpoint, $model, $requestId, $cost, $meta));
        }
    }
}
