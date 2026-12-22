<?php

namespace Kivora\Laravel\Http;

interface Transport
{
    /**
     * Send a JSON request and return the decoded body with response meta.
     *
     * @param  array<string, mixed>|null  $body
     * @return array{0: array<string, mixed>, 1: ResponseMeta}
     */
    public function request(string $method, string $path, ?array $body, RequestOptions $options): array;

    /**
     * Open a server sent events stream. Returns raw text lines and meta.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: iterable<string>, 1: ResponseMeta}
     */
    public function stream(string $path, array $body, RequestOptions $options): array;
}
