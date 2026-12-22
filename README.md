# Kivora SDKs

Official-style client libraries for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a
prepaid wallet. Base URL `https://kivoraai.io/v1`, keys look like `kiv_live_...`.

| SDK | Folder | Package | Install | Runtime |
| --- | --- | --- | --- | --- |
| Python | [`python`](python) | `kivora` | `pip install kivora` | 3.9+, sync and async, `httpx` only |
| TypeScript / JavaScript | [`javascript`](javascript) | `kivora` | `npm install kivora` | Node 18+, Deno, Bun, browsers, ESM and CJS, no dependencies |
| Rust | [`rust`](rust) | `kivora` | `cargo add kivora` | async, `reqwest` + `serde` |
| Go | [`go`](go) | `github.com/vyloxi/kivora-sdks/go` | `go get github.com/vyloxi/kivora-sdks/go` | Go 1.21+, standard library only |
| Laravel | [`laravel`](laravel) | `kivora/laravel` | `composer require kivora/laravel` | PHP 8.1+, Laravel 10 to 12, facade, queue job, `Kivora::fake()` |

Version 0.1.0. Go is released (tag `go/v0.1.0`). Laravel is mirrored to
[VYLOXI/kivora-laravel](https://github.com/VYLOXI/kivora-laravel) for Packagist. The PyPI, npm and crates.io
uploads are pending; see [`PUBLISHING.md`](PUBLISHING.md) for the release status and steps.

## One API, five languages

Every SDK offers the same things, in the idiom of its language:

- Client from the environment: `KIVORA_API_KEY`, optional `KIVORA_BASE_URL`.
- Chat completions (blocking and streaming), tool calling with a ready made loop, JSON mode and JSON schema output.
- Embeddings, images, model catalog with prices, usage and wallet balance, account info.
- The `routing` object (strategy, fallback, max price), idempotency keys, project header.
- Automatic retries with exponential backoff and jitter on 429, 5xx and network errors, honouring `Retry-After`.
  Billing errors, `free_limit_reached` and idempotency conflicts are never retried.
- Timeouts, typed errors (authentication, insufficient balance, budget, rate limit, bad request, not found, conflict,
  server) that carry the Kivora error code, request id and the `retryable` hint.
- Cost and cache metadata from the `kivora` block (`charge_usd`, `cached`), request id and rate limit headers.
- A stream parser that tolerates what the API really sends: a final chunk with an empty `choices` list, and a
  `"delta": []` (an empty PHP array) instead of an object.

```python
reply = Kivora().chat.create(model="kivora:free", messages=[{"role": "user", "content": "Hello"}])
print(reply.text, reply.cost_usd)
```

## Tests

All five suites replay the same recorded responses from [`fixtures`](fixtures) through a local HTTP server and run
the same scenarios: success, streaming, streamed and blocking tool calls, JSON mode, retries on 429 and 503 with
`Retry-After`, errors (401, 400, 402 insufficient balance, 409), models, usage, embeddings and images.

```bash
scripts/test-all.sh              # all, or: scripts/test-all.sh python rust
```

On Windows: `powershell -File scripts/test-all.ps1`. A missing toolchain is reported as skipped, not as a pass.
Nothing here calls the real API unless you run the examples yourself with a key.

## Layout

```
fixtures/   shared response fixtures (JSON and SSE)
python/  javascript/  rust/  go/  laravel/   one folder per SDK: README, CHANGELOG, LICENSE, examples, tests
scripts/    test-all.sh, test-all.ps1
```

MIT licensed. Version 0.1.0.
