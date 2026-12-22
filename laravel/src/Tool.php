<?php

namespace Kivora\Laravel;

use Closure;

/** A function the model may call, with the code that runs it. */
final class Tool
{
    /**
     * @param  array<string, mixed>  $parameters  JSON schema object
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $parameters,
        private readonly Closure $handler,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function make(string $name, string $description, array $parameters, callable $handler): self
    {
        return new self($name, $description, $parameters ?: ['type' => 'object', 'properties' => new \stdClass], Closure::fromCallable($handler));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function run(array $arguments): mixed
    {
        return ($this->handler)($arguments);
    }

    /**
     * @return array<string, mixed>
     */
    public function spec(): array
    {
        return ['type' => 'function', 'function' => ['name' => $this->name, 'description' => $this->description, 'parameters' => $this->parameters]];
    }
}
