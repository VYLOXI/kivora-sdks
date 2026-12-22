<?php

namespace Kivora\Laravel\Responses;

use Kivora\Laravel\Http\ResponseMeta;

final class ImageResponse
{
    /**
     * @param  list<array{url?: string, b64_json?: string, revised_prompt?: string}>  $images
     */
    public function __construct(
        public readonly array $images,
        public readonly ?KivoraBlock $kivora,
        public readonly ResponseMeta $meta,
    ) {}

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return array_values(array_filter(array_map(fn ($i) => $i['url'] ?? null, $this->images)));
    }

    public function costUsd(): ?float
    {
        return $this->kivora?->chargeUsd;
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d, ResponseMeta $meta): self
    {
        return new self($d['data'] ?? [], KivoraBlock::fromArray($d['kivora'] ?? null), $meta);
    }
}
