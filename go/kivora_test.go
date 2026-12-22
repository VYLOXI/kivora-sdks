package kivora_test

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"math"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	kivora "github.com/vyloxi/kivora-sdks/go"
)

type scripted struct {
	status  int
	fixture string
	headers map[string]string
}

type recorded struct {
	Method string
	Path   string
	Header http.Header
	Body   map[string]any
}

type mock struct {
	mu       sync.Mutex
	script   []scripted
	requests []recorded
	srv      *httptest.Server
}

var defaults = map[string]string{
	"POST /v1/chat/completions":   "chat_ok.json",
	"POST /v1/embeddings":         "embeddings.json",
	"POST /v1/images/generations": "images.json",
	"GET /v1/models":              "models.json",
	"GET /v1/usage":               "usage.json",
	"GET /v1/me":                  "me.json",
}

func newMock(t *testing.T) *mock {
	m := &mock{}
	m.srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		var body map[string]any
		_ = json.Unmarshal(raw, &body)
		m.mu.Lock()
		m.requests = append(m.requests, recorded{Method: r.Method, Path: r.URL.Path, Header: r.Header.Clone(), Body: body})
		var s scripted
		if len(m.script) > 0 {
			s, m.script = m.script[0], m.script[1:]
		} else if f, ok := defaults[r.Method+" "+r.URL.Path]; ok {
			s = scripted{status: 200, fixture: f}
		} else {
			s = scripted{status: 404, fixture: "error_400.json"}
		}
		m.mu.Unlock()
		data, err := os.ReadFile(filepath.Join("..", "fixtures", s.fixture))
		if err != nil {
			t.Errorf("fixture: %v", err)
		}
		ctype := "application/json"
		if strings.HasSuffix(s.fixture, ".sse") {
			ctype = "text/event-stream"
		}
		w.Header().Set("Content-Type", ctype)
		w.Header().Set("X-Kivora-Request-ID", "req_hdr")
		w.Header().Set("X-RateLimit-Limit", "60")
		w.Header().Set("X-RateLimit-Remaining", "59")
		w.Header().Set("X-RateLimit-Reset", "12")
		for k, v := range s.headers {
			w.Header().Set(k, v)
		}
		w.WriteHeader(s.status)
		_, _ = w.Write(data)
	}))
	t.Cleanup(m.srv.Close)
	return m
}

func (m *mock) queue(status int, fixture string, headers map[string]string) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.script = append(m.script, scripted{status, fixture, headers})
}

func (m *mock) reqs() []recorded {
	m.mu.Lock()
	defer m.mu.Unlock()
	return append([]recorded(nil), m.requests...)
}

func setup(t *testing.T) (*mock, *kivora.Client) {
	m := newMock(t)
	c, err := kivora.NewClient(kivora.WithAPIKey("kiv_live_test"), kivora.WithBaseURL(m.srv.URL+"/v1"), kivora.WithMaxRetries(2))
	if err != nil {
		t.Fatal(err)
	}
	return m, c
}

func req() *kivora.ChatRequest {
	return &kivora.ChatRequest{Model: "kivora:free", Messages: []kivora.Message{kivora.UserMessage("Say hello in three languages.")}}
}

func near(a, b float64) bool { return math.Abs(a-b) < 1e-9 }

func TestSuccessAndMetadata(t *testing.T) {
	m, c := setup(t)
	r := req()
	r.MaxTokens = 50
	got, err := c.Chat.Create(context.Background(), r)
	if err != nil {
		t.Fatal(err)
	}
	if got.Text() != "Hello, Bonjour, Hola." {
		t.Fatalf("text %q", got.Text())
	}
	if cost, ok := got.CostUSD(); !ok || !near(cost, 0.000041) {
		t.Fatalf("cost %v %v", cost, ok)
	}
	if got.RequestID() != "req_8f2c" || got.Meta.RateLimit.Limit != 60 || got.Meta.RateLimit.Remaining != 59 {
		t.Fatalf("meta %+v", got.Meta)
	}
	if got.Usage.TotalTokens != 23 {
		t.Fatal("usage")
	}
	rq := m.reqs()[0]
	if rq.Header.Get("Authorization") != "Bearer kiv_live_test" || rq.Body["max_tokens"].(float64) != 50 {
		t.Fatalf("request %+v", rq)
	}
	if _, has := rq.Body["temperature"]; has {
		t.Fatal("temperature should be omitted")
	}
	if !strings.HasPrefix(rq.Header.Get("User-Agent"), "kivora-go/") {
		t.Fatal("user agent")
	}
}

func TestRoutingIdempotencyProject(t *testing.T) {
	m, c := setup(t)
	r := req()
	r.Routing = &kivora.Routing{Strategy: "cheapest", Fallback: kivora.Bool(true), MaxPrice: &kivora.MaxPrice{Input: 1, Output: 2}}
	if _, err := c.Chat.Create(context.Background(), r, kivora.WithIdempotencyKey("order-1"), kivora.WithRequestProject("proj_1")); err != nil {
		t.Fatal(err)
	}
	rq := m.reqs()[0]
	routing := rq.Body["routing"].(map[string]any)
	if routing["strategy"] != "cheapest" || routing["fallback"] != true {
		t.Fatalf("routing %v", routing)
	}
	if rq.Header.Get("Idempotency-Key") != "order-1" || rq.Header.Get("X-Kivora-Project") != "proj_1" {
		t.Fatal("headers")
	}
}

func TestStreamingEmptyDeltaAndEmptyChoices(t *testing.T) {
	m, c := setup(t)
	m.queue(200, "chat_stream.sse", nil)
	s, err := c.Chat.Stream(context.Background(), req())
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	var text strings.Builder
	for s.Next() {
		text.WriteString(s.Chunk().Text())
	}
	if s.Err() != nil || text.String() != "Hello" {
		t.Fatalf("text %q err %v", text.String(), s.Err())
	}
	final, err := s.Completion()
	if err != nil {
		t.Fatal(err)
	}
	if final.Text() != "Hello" || final.FinishReason() != "stop" || final.Usage.TotalTokens != 7 {
		t.Fatalf("final %+v", final)
	}
	if cost, _ := final.CostUSD(); !near(cost, 0.000012) {
		t.Fatalf("cost %v", cost)
	}
	if m.reqs()[0].Body["stream"] != true {
		t.Fatal("stream flag")
	}
}

func TestStreamedToolCall(t *testing.T) {
	m, c := setup(t)
	m.queue(200, "chat_stream_tool.sse", nil)
	s, err := c.Chat.Stream(context.Background(), req())
	if err != nil {
		t.Fatal(err)
	}
	defer s.Close()
	final, err := s.Completion()
	if err != nil {
		t.Fatal(err)
	}
	calls := final.ToolCalls()
	if len(calls) != 1 || calls[0].Function.Name != "get_weather" || calls[0].Function.Arguments != `{"city":"Douala"}` {
		t.Fatalf("calls %+v", calls)
	}
	if final.FinishReason() != "tool_calls" {
		t.Fatal("finish reason")
	}
}

func TestToolLoop(t *testing.T) {
	m, c := setup(t)
	m.queue(200, "chat_tool_call.json", nil)
	m.queue(200, "chat_tool_final.json", nil)
	tool := kivora.Tool{
		Name:        "get_weather",
		Description: "Weather for a city",
		Parameters:  map[string]any{"type": "object", "properties": map[string]any{"city": map[string]any{"type": "string"}}},
		Run: func(ctx context.Context, args json.RawMessage) (any, error) {
			var a struct{ City string }
			if err := json.Unmarshal(args, &a); err != nil {
				return nil, err
			}
			return map[string]any{"city": a.City, "temp_c": 29}, nil
		},
	}
	run, err := c.Chat.RunTools(context.Background(), req(), []kivora.Tool{tool}, 5)
	if err != nil {
		t.Fatal(err)
	}
	if run.Completion.Text() != "It is 29 C and cloudy in Douala." || run.Rounds != 2 || !near(run.TotalCostUSD, 0.00008) {
		t.Fatalf("run %+v", run)
	}
	rs := m.reqs()
	tools := rs[0].Body["tools"].([]any)
	if tools[0].(map[string]any)["function"].(map[string]any)["name"] != "get_weather" {
		t.Fatal("tool spec")
	}
	msgs := rs[1].Body["messages"].([]any)
	last := msgs[len(msgs)-1].(map[string]any)
	if last["role"] != "tool" || last["tool_call_id"] != "call_1" || !strings.Contains(last["content"].(string), "29") {
		t.Fatalf("tool message %v", last)
	}
}

func TestJSONModeAndCached(t *testing.T) {
	m, c := setup(t)
	m.queue(200, "chat_json.json", nil)
	var out struct{ City string }
	comp, err := c.Chat.JSON(context.Background(), req(), &out)
	if err != nil || out.City != "Paris" {
		t.Fatalf("%v %+v", err, out)
	}
	if !comp.Kivora.Cached {
		t.Fatal("cached flag")
	}
	rf := m.reqs()[0].Body["response_format"].(map[string]any)
	if rf["type"] != "json_object" {
		t.Fatal("response_format")
	}
}

func TestRetry429ThenSuccess(t *testing.T) {
	m, c := setup(t)
	m.queue(429, "error_429.json", map[string]string{"Retry-After": "0"})
	got, err := c.Chat.Create(context.Background(), req())
	if err != nil || got.Meta.Attempts != 2 {
		t.Fatalf("err %v", err)
	}
}

func TestRetry503Twice(t *testing.T) {
	m, c := setup(t)
	m.queue(503, "error_503.json", map[string]string{"Retry-After": "0"})
	m.queue(503, "error_503.json", map[string]string{"Retry-After": "0"})
	got, err := c.Chat.Create(context.Background(), req())
	if err != nil || got.Meta.Attempts != 3 {
		t.Fatalf("err %v", err)
	}
}

func TestRetriesExhausted(t *testing.T) {
	m, c := setup(t)
	for i := 0; i < 3; i++ {
		m.queue(503, "error_503.json", map[string]string{"Retry-After": "0"})
	}
	_, err := c.Chat.Create(context.Background(), req())
	if !errors.Is(err, kivora.ErrServer) {
		t.Fatalf("err %v", err)
	}
	if kivora.RequestIDOf(err) != "req_e503" || len(m.reqs()) != 3 {
		t.Fatal("request id or attempts")
	}
}

func TestTypedErrorsNotRetried(t *testing.T) {
	cases := []struct {
		status  int
		fixture string
		target  error
		code    string
	}{
		{401, "error_401.json", kivora.ErrAuthentication, "invalid_api_key"},
		{400, "error_400.json", kivora.ErrBadRequest, "invalid_request"},
		{402, "error_402.json", kivora.ErrInsufficientBalance, "insufficient_balance"},
		{409, "error_409.json", kivora.ErrConflict, "idempotency_conflict"},
	}
	for _, tc := range cases {
		m, c := setup(t)
		m.queue(tc.status, tc.fixture, nil)
		_, err := c.Chat.Create(context.Background(), req())
		if !errors.Is(err, tc.target) {
			t.Fatalf("%d: %v", tc.status, err)
		}
		api, ok := kivora.AsAPIError(err)
		if !ok || api.Code != tc.code || api.Status != tc.status || api.RequestID == "" {
			t.Fatalf("%d: %+v", tc.status, api)
		}
		if len(m.reqs()) != 1 {
			t.Fatalf("%d was retried", tc.status)
		}
	}
}

func TestInsufficientBalanceHelper(t *testing.T) {
	m, c := setup(t)
	m.queue(402, "error_402.json", nil)
	_, err := c.Chat.Create(context.Background(), req())
	if !kivora.IsInsufficientBalance(err) || !strings.Contains(err.Error(), "wallet balance is too low") {
		t.Fatalf("err %v", err)
	}
}

func TestModelsUsageEmbeddingsImagesAccount(t *testing.T) {
	_, c := setup(t)
	ctx := context.Background()
	models, err := c.Models.List(ctx, "language")
	if err != nil || len(models) != 2 || models[0].ID != "deepseek-v3" {
		t.Fatalf("models %v %v", models, err)
	}
	if !models[0].Capabilities.Tools || models[0].Pricing.Input != 0.4 || !models[1].IsFree() || !near(models[0].EstimateCost(1_000_000, 1_000_000), 1.5) {
		t.Fatal("model details")
	}
	u, err := c.Usage.Get(ctx, 7)
	if err != nil || u.BalanceUSD() != 18.5 || u.Requests != 1840 {
		t.Fatalf("usage %+v %v", u, err)
	}
	if b, _ := c.Usage.Balance(ctx); b != 18.5 {
		t.Fatal("balance")
	}
	e, err := c.Embeddings.Create(ctx, &kivora.EmbeddingRequest{Model: "embed-1", Input: []string{"a", "b"}})
	if err != nil || e.Vectors()[1][2] != -1 {
		t.Fatalf("embeddings %v", err)
	}
	if cost, _ := e.CostUSD(); !near(cost, 1e-6) {
		t.Fatal("embedding cost")
	}
	img, err := c.Images.Generate(ctx, &kivora.ImageRequest{Model: "img-1", Prompt: "a lighthouse", N: 1})
	if err != nil || !strings.HasSuffix(img.Data[0].URL, "img1.png") {
		t.Fatalf("images %v", err)
	}
	if cost, _ := img.CostUSD(); !near(cost, 0.04) {
		t.Fatal("image cost")
	}
	acc, err := c.Usage.Account(ctx)
	if err != nil || acc.Organization != "Acme" {
		t.Fatalf("account %v", err)
	}
}

func TestEnvConstructionAndMissingKey(t *testing.T) {
	m := newMock(t)
	t.Setenv("KIVORA_API_KEY", "kiv_live_env")
	t.Setenv("KIVORA_BASE_URL", m.srv.URL+"/v1/")
	c, err := kivora.NewClient()
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.Chat.Create(context.Background(), req()); err != nil {
		t.Fatal(err)
	}
	if m.reqs()[0].Header.Get("Authorization") != "Bearer kiv_live_env" {
		t.Fatal("env key not used")
	}
	t.Setenv("KIVORA_API_KEY", "")
	if _, err := kivora.NewClient(); !errors.Is(err, kivora.ErrMissingAPIKey) {
		t.Fatalf("err %v", err)
	}
}

func TestConnectionError(t *testing.T) {
	c, _ := kivora.NewClient(kivora.WithAPIKey("k"), kivora.WithBaseURL("http://127.0.0.1:1/v1"), kivora.WithMaxRetries(0))
	_, err := c.Models.List(context.Background(), "")
	var ce *kivora.ConnectionError
	if !errors.As(err, &ce) {
		t.Fatalf("err %v", err)
	}
}

func TestTimeout(t *testing.T) {
	slow := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		time.Sleep(300 * time.Millisecond)
	}))
	defer slow.Close()
	c, _ := kivora.NewClient(kivora.WithAPIKey("k"), kivora.WithBaseURL(slow.URL), kivora.WithMaxRetries(0), kivora.WithTimeout(50*time.Millisecond))
	if _, err := c.Models.List(context.Background(), ""); err == nil {
		t.Fatal("expected a timeout")
	}
}
