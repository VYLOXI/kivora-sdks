package kivora

import (
	"context"
	"encoding/json"
	"fmt"
)

// ChatRequest is a chat completion request. Optional fields use pointers or zero values.
type ChatRequest struct {
	Model            string
	Messages         []Message
	Temperature      *float64
	TopP             *float64
	MaxTokens        int
	Stop             []string
	N                int
	Seed             *int
	FrequencyPenalty *float64
	PresencePenalty  *float64
	Tools            []ToolSpec
	ToolChoice       any
	ResponseFormat   map[string]any
	Routing          *Routing
	// Extra holds any other body field the API accepts.
	Extra map[string]any
}

// MarshalJSON writes the wire format.
func (r ChatRequest) MarshalJSON() ([]byte, error) {
	return json.Marshal(r.body(false))
}

func (r ChatRequest) body(stream bool) map[string]any {
	m := map[string]any{"model": r.Model, "messages": r.Messages}
	set := func(k string, v any, ok bool) {
		if ok {
			m[k] = v
		}
	}
	set("temperature", r.Temperature, r.Temperature != nil)
	set("top_p", r.TopP, r.TopP != nil)
	set("max_tokens", r.MaxTokens, r.MaxTokens > 0)
	set("stop", r.Stop, len(r.Stop) > 0)
	set("n", r.N, r.N > 0)
	set("seed", r.Seed, r.Seed != nil)
	set("frequency_penalty", r.FrequencyPenalty, r.FrequencyPenalty != nil)
	set("presence_penalty", r.PresencePenalty, r.PresencePenalty != nil)
	set("tools", r.Tools, len(r.Tools) > 0)
	set("tool_choice", r.ToolChoice, r.ToolChoice != nil)
	set("response_format", r.ResponseFormat, r.ResponseFormat != nil)
	set("routing", r.Routing, r.Routing != nil)
	for k, v := range r.Extra {
		m[k] = v
	}
	if stream {
		m["stream"] = true
		if _, ok := m["stream_options"]; !ok {
			m["stream_options"] = map[string]any{"include_usage": true}
		}
	}
	return m
}

// JSONObject is the response_format for JSON mode.
func JSONObject() map[string]any { return map[string]any{"type": "json_object"} }

// JSONSchema is the response_format asking for output that matches a schema (the model must support it).
func JSONSchema(name string, schema map[string]any) map[string]any {
	return map[string]any{
		"type":        "json_schema",
		"json_schema": map[string]any{"name": name, "schema": schema, "strict": true},
	}
}

// ChatService handles chat completions.
type ChatService struct{ c *Client }

// Create sends a chat completion request.
func (s *ChatService) Create(ctx context.Context, req *ChatRequest, opts ...RequestOption) (*ChatCompletion, error) {
	var out ChatCompletion
	meta, err := s.c.doJSON(ctx, "POST", "/chat/completions", req.body(false), &out, opts)
	if err != nil {
		return nil, err
	}
	out.Meta = meta
	return &out, nil
}

// JSON asks for JSON mode and decodes the answer into v. It returns the completion for cost and request id.
func (s *ChatService) JSON(ctx context.Context, req *ChatRequest, v any, opts ...RequestOption) (*ChatCompletion, error) {
	r := *req
	if r.ResponseFormat == nil {
		r.ResponseFormat = JSONObject()
	}
	c, err := s.Create(ctx, &r, opts...)
	if err != nil {
		return nil, err
	}
	return c, c.DecodeJSON(v)
}

// ToolRun is the result of RunTools.
type ToolRun struct {
	Completion   *ChatCompletion
	Messages     []Message
	Rounds       int
	TotalCostUSD float64
}

// RunTools runs the call/answer loop: it executes the tools the model asks for until it gives a final answer.
func (s *ChatService) RunTools(ctx context.Context, req *ChatRequest, tools []Tool, maxRounds int, opts ...RequestOption) (*ToolRun, error) {
	if maxRounds <= 0 {
		maxRounds = 8
	}
	r := *req
	r.Tools = ToolSpecs(tools)
	r.Messages = append([]Message(nil), req.Messages...)
	byName := map[string]Tool{}
	for _, t := range tools {
		byName[t.Name] = t
	}
	total := 0.0
	for round := 1; round <= maxRounds; round++ {
		c, err := s.Create(ctx, &r, opts...)
		if err != nil {
			return nil, err
		}
		if cost, ok := c.CostUSD(); ok {
			total += cost
		}
		calls := c.ToolCalls()
		if len(calls) == 0 {
			return &ToolRun{Completion: c, Messages: r.Messages, Rounds: round, TotalCostUSD: total}, nil
		}
		r.Messages = append(r.Messages, c.Message())
		for _, call := range calls {
			var out any
			t, ok := byName[call.Function.Name]
			if !ok {
				out = map[string]any{"error": "unknown tool " + call.Function.Name}
			} else {
				res, err := t.Run(ctx, json.RawMessage(call.Function.Arguments))
				if err != nil {
					out = map[string]any{"error": err.Error()}
				} else {
					out = res
				}
			}
			content, isString := out.(string)
			if !isString {
				b, _ := json.Marshal(out)
				content = string(b)
			}
			r.Messages = append(r.Messages, ToolResultMessage(call.ID, content))
		}
	}
	return nil, fmt.Errorf("kivora: tool loop did not finish within %d rounds", maxRounds)
}

// EmbeddingsService handles /embeddings.
type EmbeddingsService struct{ c *Client }

// Create embeds the input texts.
func (s *EmbeddingsService) Create(ctx context.Context, req *EmbeddingRequest, opts ...RequestOption) (*EmbeddingResponse, error) {
	var out EmbeddingResponse
	meta, err := s.c.doJSON(ctx, "POST", "/embeddings", req, &out, opts)
	if err != nil {
		return nil, err
	}
	out.Meta = meta
	return &out, nil
}

// Vectors returns just the vectors, in order.
func (e *EmbeddingResponse) Vectors() [][]float64 {
	v := make([][]float64, len(e.Data))
	for i, d := range e.Data {
		v[i] = d.Embedding
	}
	return v
}

// CostUSD is the exact charge, when reported.
func (e *EmbeddingResponse) CostUSD() (float64, bool) {
	if e.Kivora == nil || e.Kivora.ChargeUSD == nil {
		return 0, false
	}
	return float64(*e.Kivora.ChargeUSD), true
}

// ImagesService handles /images/generations.
type ImagesService struct{ c *Client }

// Generate creates images from a prompt.
func (s *ImagesService) Generate(ctx context.Context, req *ImageRequest, opts ...RequestOption) (*ImageResponse, error) {
	var out ImageResponse
	meta, err := s.c.doJSON(ctx, "POST", "/images/generations", req, &out, opts)
	if err != nil {
		return nil, err
	}
	out.Meta = meta
	return &out, nil
}

// CostUSD is the exact charge, when reported.
func (r *ImageResponse) CostUSD() (float64, bool) {
	if r.Kivora == nil || r.Kivora.ChargeUSD == nil {
		return 0, false
	}
	return float64(*r.Kivora.ChargeUSD), true
}

// ModelsService handles the catalog.
type ModelsService struct{ c *Client }

// List returns models with context length, capabilities and USD per million token prices.
// category may be empty.
func (s *ModelsService) List(ctx context.Context, category string, opts ...RequestOption) ([]Model, error) {
	path := "/models"
	if category != "" {
		path += "?category=" + category
	}
	var out struct {
		Data []Model `json:"data"`
	}
	if _, err := s.c.doJSON(ctx, "GET", path, nil, &out, opts); err != nil {
		return nil, err
	}
	return out.Data, nil
}

// Get returns one model.
func (s *ModelsService) Get(ctx context.Context, id string, opts ...RequestOption) (*Model, error) {
	var m Model
	if _, err := s.c.doJSON(ctx, "GET", "/models/"+id, nil, &m, opts); err != nil {
		return nil, err
	}
	return &m, nil
}

// UsageService handles usage, balance and account info.
type UsageService struct{ c *Client }

// Get returns usage totals and the wallet for the last days (max 90).
func (s *UsageService) Get(ctx context.Context, days int, opts ...RequestOption) (*UsageReport, error) {
	var out UsageReport
	meta, err := s.c.doJSON(ctx, "GET", fmt.Sprintf("/usage?days=%d", days), nil, &out, opts)
	if err != nil {
		return nil, err
	}
	out.Meta = meta
	return &out, nil
}

// Balance returns the spendable wallet balance in USD.
func (s *UsageService) Balance(ctx context.Context, opts ...RequestOption) (float64, error) {
	u, err := s.Get(ctx, 1, opts...)
	if err != nil {
		return 0, err
	}
	return u.BalanceUSD(), nil
}

// Account returns the organization and user behind the key.
func (s *UsageService) Account(ctx context.Context, opts ...RequestOption) (*Account, error) {
	var a Account
	if _, err := s.c.doJSON(ctx, "GET", "/me", nil, &a, opts); err != nil {
		return nil, err
	}
	return &a, nil
}
