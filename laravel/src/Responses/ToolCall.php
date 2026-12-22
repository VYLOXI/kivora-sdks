<?php

namespace Kivora\Laravel\Responses;

use JsonException;

final class ToolCall
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $arguments,
    ) {}

    /**
     * Decode the JSON arguments.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException
     */
    public function decode(): array
    {
        if (trim($this->arguments) === '') {
            return [];
        }
        $data = json_decode($this->arguments, true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : ['value' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'type' => 'function', 'function' => ['name' => $this->name, 'arguments' => $this->arguments]];
    }

    /**
     * @param  array<string, mixed>  $d
     */
    public static function fromArray(array $d): self
    {
        return new self((string) ($d['id'] ?? ''), (string) ($d['function']['name'] ?? ''), (string) ($d['function']['arguments'] ?? ''));
    }
}
