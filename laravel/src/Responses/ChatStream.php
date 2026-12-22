<?php

namespace Kivora\Laravel\Responses;

use Generator;
use IteratorAggregate;
use Kivora\Laravel\Http\ResponseMeta;
use Traversable;

/**
 * Iterate chunks, or use text() for plain text and collect() for the assembled completion.
 *
 * @implements IteratorAggregate<int, ChatChunk>
 */
final class ChatStream implements IteratorAggregate
{
    private string $id = '';

    private string $model = '';

    private string $content = '';

    private ?string $finish = null;

    private ?Usage $usage = null;

    private ?KivoraBlock $kivora = null;

    /** @var array<int, array{id: string, name: string, args: string}> */
    private array $tools = [];

    private bool $started = false;

    /**
     * @param  iterable<string>  $lines
     */
    public function __construct(private readonly iterable $lines, public readonly ResponseMeta $meta) {}

    /**
     * @return Generator<int, ChatChunk>
     */
    public function getIterator(): Traversable
    {
        if ($this->started) {
            throw new \LogicException('The stream was already consumed.');
        }
        $this->started = true;
        $data = [];
        foreach ($this->lines as $line) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($data === []) {
                    continue;
                }
                $chunk = ChatChunk::parse(implode("\n", $data), $this->meta->requestId);
                $data = [];
                if ($chunk === null) {
                    return;
                }
                $this->absorb($chunk);
                yield $chunk;

                continue;
            }
            if ($line[0] === ':') {
                continue;
            }
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            if ($name === 'data') {
                $data[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            }
        }
        if ($data !== []) {
            $chunk = ChatChunk::parse(implode("\n", $data), $this->meta->requestId);
            if ($chunk !== null) {
                $this->absorb($chunk);
                yield $chunk;
            }
        }
    }

    /**
     * Only the text pieces.
     *
     * @return Generator<int, string>
     */
    public function text(): Generator
    {
        foreach ($this as $chunk) {
            $t = $chunk->text();
            if ($t !== '') {
                yield $t;
            }
        }
    }

    /** Read to the end (if not read yet) and return the assembled completion, with usage and charge. */
    public function collect(): ChatCompletion
    {
        if (! $this->started) {
            foreach ($this as $_) {
                // drain
            }
        }
        ksort($this->tools);
        $calls = array_values(array_map(fn ($t) => new ToolCall($t['id'], $t['name'], $t['args']), $this->tools));

        return new ChatCompletion(
            $this->id, $this->model, ($this->content === '' && $calls !== []) ? null : $this->content, $calls,
            $this->finish, $this->usage, $this->kivora, $this->meta,
        );
    }

    private function absorb(ChatChunk $c): void
    {
        $this->id = $c->id !== '' ? $c->id : $this->id;
        $this->model = $c->model !== '' ? $c->model : $this->model;
        $this->usage = $c->usage ?? $this->usage;
        $this->kivora = $c->kivora ?? $this->kivora;
        foreach ($c->choices as $ch) {
            if ($ch['index'] !== 0) {
                continue;
            }
            $this->content .= $ch['content'] ?? '';
            $this->finish = $ch['finish_reason'] ?? $this->finish;
            foreach ($ch['tool_calls'] as $pos => $td) {
                $i = (int) ($td['index'] ?? $pos);
                $slot = $this->tools[$i] ?? ['id' => '', 'name' => '', 'args' => ''];
                $slot['id'] = $td['id'] ?? $slot['id'];
                $slot['name'] .= $td['function']['name'] ?? '';
                $slot['args'] .= $td['function']['arguments'] ?? '';
                $this->tools[$i] = $slot;
            }
        }
    }
}
