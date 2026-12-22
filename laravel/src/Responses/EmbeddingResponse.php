<?php

namespace Kivora\Laravel\Responses;

use Kivora\Laravel\Http\ResponseMeta;

final class EmbeddingResponse
{
    /**
     * @param  list<list<float>>  $vectors
     */
    public function __construct(
        public readonly array $vectors,
        public readonly string $model,
        public readonly ?Usage $usage,
        public readonly ?KivoraBlock $kivora,
        public readonly ResponseMeta $meta,
    ) {}

    public function costUsd(): ?float
    {
        return $this->kivora?->chargeUsd;
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d, ResponseMeta $meta): self
    {
        $data = $d['data'] ?? [];
        usort($data, fn ($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        return new self(
            array_map(fn ($i) => array_map('floatval', $i['embedding'] ?? []), $data),
            (string) ($d['model'] ?? ''), Usage::fromArray($d['usage'] ?? null), KivoraBlock::fromArray($d['kivora'] ?? null), $meta,
        );
    }
}
