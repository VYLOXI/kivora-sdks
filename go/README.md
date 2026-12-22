# kivora-go

Go SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a prepaid wallet.
Standard library only, Go 1.21+, context aware.

```bash
go get github.com/vyloxi/kivora-sdks/go
export KIVORA_API_KEY="kiv_live_..."   # optional: KIVORA_BASE_URL (default https://kivoraai.io/v1)
```

## Quickstart

```go
package main

import (
	"context"
	"fmt"
	"log"

	kivora "github.com/vyloxi/kivora-sdks/go"
)

func main() {
	client, err := kivora.NewClient() // reads KIVORA_API_KEY
	if err != nil {
		log.Fatal(err)
	}
	reply, err := client.Chat.Create(context.Background(), &kivora.ChatRequest{
		Model:    "kivora:free",
		Messages: []kivora.Message{kivora.UserMessage("Say hello in three languages.")},
	})
	if err != nil {
		log.Fatal(err)
	}
	cost, _ := reply.CostUSD()
	fmt.Println(reply.Text(), cost, reply.RequestID())
}
```

## Streaming

```go
stream, err := client.Chat.Stream(ctx, &kivora.ChatRequest{Model: "kivora:fast", Messages: msgs})
if err != nil { log.Fatal(err) }
defer stream.Close()
for stream.Next() {
	fmt.Print(stream.Chunk().Text())
}
if err := stream.Err(); err != nil { log.Fatal(err) }
final, _ := stream.Completion() // usage and exact charge
```

The parser accepts the final chunk with an empty `choices` list and deltas sent as `[]`.

## Tool calling

```go
weather := kivora.Tool{
	Name:        "get_weather",
	Description: "Weather for a city",
	Parameters:  map[string]any{"type": "object", "properties": map[string]any{"city": map[string]any{"type": "string"}}},
	Run: func(ctx context.Context, args json.RawMessage) (any, error) {
		var a struct{ City string }
		if err := json.Unmarshal(args, &a); err != nil { return nil, err }
		return map[string]any{"city": a.City, "temp_c": 29}, nil
	},
}
run, err := client.Chat.RunTools(ctx, &kivora.ChatRequest{Model: "kivora:auto", Messages: msgs}, []kivora.Tool{weather}, 5)
fmt.Println(run.Completion.Text(), run.TotalCostUSD)
```

By hand: `completion.ToolCalls()`, `call.DecodeArguments(&v)`, append `completion.Message()` and
`kivora.ToolResultMessage(id, content)`.

## Structured output

```go
var out struct{ City string }
_, err := client.Chat.JSON(ctx, &kivora.ChatRequest{Model: "kivora:auto", Messages: msgs}, &out) // JSON mode
req.ResponseFormat = kivora.JSONSchema("place", schema)                                           // JSON schema
```

## Routing, idempotency, project, timeouts

```go
req.Routing = &kivora.Routing{Strategy: "cheapest", Fallback: kivora.Bool(true), MaxPrice: &kivora.MaxPrice{Input: 1, Output: 2}}
reply, err := client.Chat.Create(ctx, req,
	kivora.WithIdempotencyKey("order-1042-summary"),
	kivora.WithRequestTimeout(30*time.Second),
	kivora.WithRequestMaxRetries(3),
)
```

## Other endpoints

```go
client.Embeddings.Create(ctx, &kivora.EmbeddingRequest{Model: "EMBEDDING_MODEL_ID", Input: []string{"a", "b"}}) // .Vectors()
client.Images.Generate(ctx, &kivora.ImageRequest{Model: "IMAGE_MODEL_ID", Prompt: "A lighthouse at dawn", N: 1})
client.Models.List(ctx, "")        // Pricing.Input / Pricing.Output (USD per 1M tokens), Capabilities, IsFree()
client.Usage.Get(ctx, 30)          // .BalanceUSD(), .ChargedUSD
client.Usage.Account(ctx)
```

## Retries and errors

Defaults: 2 retries, 60 s timeout (`WithMaxRetries`, `WithTimeout`). Exponential backoff with jitter, `Retry-After`
honoured on 429, 5xx and network errors retried. Billing errors, `free_limit_reached` and idempotency conflicts are
never retried. Send an idempotency key when you retry after a timeout.

```go
_, err := client.Chat.Create(ctx, req)
switch {
case kivora.IsInsufficientBalance(err):
	log.Println("add credit, request", kivora.RequestIDOf(err))
case errors.Is(err, kivora.ErrRateLimit):
	api, _ := kivora.AsAPIError(err)
	log.Println("slow down", api.RetryAfter())
case err != nil:
	if api, ok := kivora.AsAPIError(err); ok {
		log.Println(api.Status, api.Code, api.Message, api.RequestID)
	}
}
```

Sentinels: `ErrAuthentication`, `ErrInsufficientBalance`, `ErrBudgetExceeded`, `ErrPermissionDenied`, `ErrNotFound`,
`ErrBadRequest`, `ErrConflict`, `ErrRateLimit`, `ErrServer`. Also `*ConnectionError` and `*StreamError`.

## Development

```bash
go test ./... && go vet ./... && gofmt -l .
```

Tests replay `../fixtures` through `httptest`. MIT licensed.

Module path note: this module is `github.com/vyloxi/kivora-sdks/go`. To publish it, put the contents of this folder
in a public repository with that path (or change the `module` line and the imports to your own path) and tag `go/v0.1.0` (the module lives in the `go` subfolder of the monorepo).
