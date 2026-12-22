# Changelog

## 0.1.0

- First release: chat completions (blocking and streaming), tool calling helpers, JSON mode and JSON schema,
  embeddings, images, model catalog with prices, usage and wallet balance, account info.
- `routing` options, idempotency keys, project header.
- Automatic retries with backoff on 429 and 5xx that honour `Retry-After`, timeouts, typed errors with request ids.
- Cost and cache metadata from the `kivora` block, rate limit headers.
- Stream parser that tolerates `"delta": []` and an empty `choices` list in the final chunk.
