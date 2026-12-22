<?php

namespace Kivora\Laravel;

use Kivora\Laravel\Exceptions\KivoraException;
use Kivora\Laravel\Http\RequestOptions;
use Kivora\Laravel\Responses\ChatCompletion;
use Kivora\Laravel\Responses\ChatStream;

/** Chat completion calls. */
final class Chat
{
    public function __construct(private readonly Kivora $client) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|RequestOptions  $options
     */
    public function create(array $params, array|RequestOptions $options = []): ChatCompletion
    {
        [$d, $meta] = $this->client->transport()->request('POST', '/chat/completions', self::body($params), RequestOptions::from($options));
        $out = ChatCompletion::fromArray($d, $meta);
        $this->client->completed('chat', $out->model ?: ($params['model'] ?? null), $out->requestId(), $out->costUsd(), $meta);

        return $out;
    }

    /**
     * Stream a completion. Iterate it, or use ->text() and ->collect().
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|RequestOptions  $options
     */
    public function stream(array $params, array|RequestOptions $options = []): ChatStream
    {
        $body = self::body($params) + ['stream' => true];
        $body['stream_options'] ??= ['include_usage' => true];
        [$lines, $meta] = $this->client->transport()->stream('/chat/completions', $body, RequestOptions::from($options));

        return new ChatStream($lines, $meta);
    }

    /**
     * Ask for JSON and return the parsed array. Pass `schema` (a JSON schema) to request a schema.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|RequestOptions  $options
     * @return array<mixed>
     */
    public function json(array $params, array|RequestOptions $options = []): array
    {
        $schema = $params['schema'] ?? null;
        $name = $params['schema_name'] ?? 'result';
        unset($params['schema'], $params['schema_name']);
        $params['response_format'] = $schema
            ? ['type' => 'json_schema', 'json_schema' => ['name' => $name, 'schema' => $schema, 'strict' => true]]
            : ['type' => 'json_object'];

        return $this->create($params, $options)->json();
    }

    /**
     * Execute the tools the model asks for until it answers.
     *
     * @param  array<string, mixed>  $params
     * @param  list<Tool>  $tools
     * @param  array<string, mixed>|RequestOptions  $options
     */
    public function runTools(array $params, array $tools, int $maxRounds = 8, array|RequestOptions $options = []): ToolRun
    {
        $byName = [];
        foreach ($tools as $t) {
            $byName[$t->name] = $t;
        }
        $params['tools'] = $tools;
        $messages = $params['messages'];
        $total = 0.0;
        for ($round = 1; $round <= $maxRounds; $round++) {
            $c = $this->create(['messages' => $messages] + $params, $options);
            $total += $c->costUsd() ?? 0.0;
            if (! $c->hasToolCalls()) {
                return new ToolRun($c, $messages, $round, $total);
            }
            $messages[] = $c->message();
            foreach ($c->toolCalls as $call) {
                try {
                    $tool = $byName[$call->name] ?? throw new \RuntimeException("unknown tool {$call->name}");
                    $out = $tool->run($call->decode());
                } catch (\Throwable $e) {
                    $out = ['error' => $e->getMessage()];
                }
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => is_string($out) ? $out : json_encode($out, JSON_UNESCAPED_UNICODE)];
            }
        }
        throw new KivoraException("Tool loop did not finish within {$maxRounds} rounds.");
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function body(array $params): array
    {
        if (isset($params['tools'])) {
            $params['tools'] = array_map(fn ($t) => $t instanceof Tool ? $t->spec() : $t, $params['tools']);
        }
        if (($params['routing'] ?? null) instanceof Routing) {
            $params['routing'] = $params['routing']->toArray();
        }

        return $params;
    }
}
