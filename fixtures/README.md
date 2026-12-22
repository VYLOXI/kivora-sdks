# Shared fixtures

Recorded-style response bodies used by the test suites of every SDK. Each SDK
starts a tiny local HTTP server that replays these files, so all five run the
same scenarios: success, streaming (including the `"delta": []` final chunk and
an empty `choices` list), tool calls (blocking and streamed), JSON mode, retry
on 429 and 503 with `Retry-After`, typed errors (401, 400, 402, 409), models,
usage and balance, embeddings and images.
