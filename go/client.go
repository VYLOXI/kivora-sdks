// Package kivora is the Go SDK for the Kivora model gateway (OpenAI compatible, prepaid wallet).
package kivora

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"math"
	"math/rand"
	"net/http"
	"os"
	"strings"
	"time"
)

// Version of this SDK.
const Version = "0.1.0"

// DefaultBaseURL is used when no base URL is configured.
const DefaultBaseURL = "https://kivoraai.io/v1"

// Client talks to the Kivora API. It is safe for concurrent use.
type Client struct {
	// Chat completions, streaming and tool loops.
	Chat *ChatService
	// Embeddings endpoint.
	Embeddings *EmbeddingsService
	// Images endpoint.
	Images *ImagesService
	// Models catalog with prices.
	Models *ModelsService
	// Usage and wallet balance.
	Usage *UsageService

	apiKey     string
	baseURL    string
	httpClient *http.Client
	timeout    time.Duration
	maxRetries int
	project    string
	headers    http.Header
}

// Option configures a Client.
type Option func(*Client)

// WithAPIKey sets the key (default: KIVORA_API_KEY).
func WithAPIKey(k string) Option { return func(c *Client) { c.apiKey = k } }

// WithBaseURL sets the base URL (default: KIVORA_BASE_URL, then https://kivoraai.io/v1).
func WithBaseURL(u string) Option { return func(c *Client) { c.baseURL = u } }

// WithHTTPClient supplies your own *http.Client.
func WithHTTPClient(h *http.Client) Option { return func(c *Client) { c.httpClient = h } }

// WithTimeout sets the default per request timeout (default 60s). Streams are bounded by the context only.
func WithTimeout(d time.Duration) Option { return func(c *Client) { c.timeout = d } }

// WithMaxRetries sets the default number of retries (default 2).
func WithMaxRetries(n int) Option { return func(c *Client) { c.maxRetries = n } }

// WithProject attributes requests to a project.
func WithProject(p string) Option { return func(c *Client) { c.project = p } }

// NewClient builds a client. It returns ErrMissingAPIKey when no key is available.
func NewClient(opts ...Option) (*Client, error) {
	c := &Client{timeout: 60 * time.Second, maxRetries: 2, headers: http.Header{}}
	for _, o := range opts {
		o(c)
	}
	if c.apiKey == "" {
		c.apiKey = os.Getenv("KIVORA_API_KEY")
	}
	if c.apiKey == "" {
		return nil, ErrMissingAPIKey
	}
	if c.baseURL == "" {
		c.baseURL = os.Getenv("KIVORA_BASE_URL")
	}
	if c.baseURL == "" {
		c.baseURL = DefaultBaseURL
	}
	c.baseURL = strings.TrimRight(c.baseURL, "/")
	if c.httpClient == nil {
		c.httpClient = &http.Client{}
	}
	c.Chat = &ChatService{c: c}
	c.Embeddings = &EmbeddingsService{c: c}
	c.Images = &ImagesService{c: c}
	c.Models = &ModelsService{c: c}
	c.Usage = &UsageService{c: c}
	return c, nil
}

// RequestOption overrides settings for one call.
type RequestOption func(*requestConfig)

type requestConfig struct {
	idempotencyKey string
	project        string
	timeout        time.Duration
	maxRetries     int
	maxRetriesSet  bool
	headers        http.Header
}

// WithIdempotencyKey makes a repeated request never execute or charge twice.
func WithIdempotencyKey(k string) RequestOption {
	return func(r *requestConfig) { r.idempotencyKey = k }
}

// WithRequestProject attributes this request to a project.
func WithRequestProject(p string) RequestOption { return func(r *requestConfig) { r.project = p } }

// WithRequestTimeout overrides the timeout for this call.
func WithRequestTimeout(d time.Duration) RequestOption {
	return func(r *requestConfig) { r.timeout = d }
}

// WithRequestMaxRetries overrides the retry count for this call.
func WithRequestMaxRetries(n int) RequestOption {
	return func(r *requestConfig) { r.maxRetries, r.maxRetriesSet = n, true }
}

// WithHeader adds a header to this call.
func WithHeader(k, v string) RequestOption {
	return func(r *requestConfig) {
		if r.headers == nil {
			r.headers = http.Header{}
		}
		r.headers.Set(k, v)
	}
}

func backoff(attempt int, retryAfter time.Duration) time.Duration {
	if retryAfter > 0 {
		if retryAfter > 30*time.Second {
			return 30 * time.Second
		}
		return retryAfter
	}
	base := math.Min(0.5*math.Pow(2, float64(attempt)), 8)
	return time.Duration(base * (0.75 + rand.Float64()*0.5) * float64(time.Second))
}

func sleep(ctx context.Context, d time.Duration) error {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-t.C:
		return nil
	}
}

// do sends a request with retries. The caller closes the returned body.
// cancel must be called when the body is no longer needed.
func (c *Client) do(ctx context.Context, method, path string, body any, stream bool, opts []RequestOption) (*http.Response, ResponseMeta, context.CancelFunc, error) {
	rc := requestConfig{timeout: c.timeout, maxRetries: c.maxRetries}
	for _, o := range opts {
		o(&rc)
	}
	var payload []byte
	if body != nil {
		b, err := json.Marshal(body)
		if err != nil {
			return nil, ResponseMeta{}, func() {}, err
		}
		payload = b
	}
	for attempt := 0; ; attempt++ {
		reqCtx, cancel := ctx, context.CancelFunc(func() {})
		if !stream && rc.timeout > 0 {
			reqCtx, cancel = context.WithTimeout(ctx, rc.timeout)
		}
		req, err := http.NewRequestWithContext(reqCtx, method, c.baseURL+path, bytes.NewReader(payload))
		if err != nil {
			cancel()
			return nil, ResponseMeta{}, func() {}, err
		}
		req.Header.Set("Authorization", "Bearer "+c.apiKey)
		req.Header.Set("Content-Type", "application/json")
		req.Header.Set("User-Agent", "kivora-go/"+Version)
		if stream {
			req.Header.Set("Accept", "text/event-stream")
		} else {
			req.Header.Set("Accept", "application/json")
		}
		project := rc.project
		if project == "" {
			project = c.project
		}
		if project != "" {
			req.Header.Set("X-Kivora-Project", project)
		}
		if rc.idempotencyKey != "" {
			req.Header.Set("Idempotency-Key", rc.idempotencyKey)
		}
		for k, vs := range rc.headers {
			req.Header[k] = vs
		}
		resp, err := c.httpClient.Do(req)
		if err != nil {
			cancel()
			if ctx.Err() != nil {
				return nil, ResponseMeta{}, func() {}, ctx.Err()
			}
			if attempt < rc.maxRetries {
				if serr := sleep(ctx, backoff(attempt, 0)); serr != nil {
					return nil, ResponseMeta{}, func() {}, serr
				}
				continue
			}
			return nil, ResponseMeta{}, func() {}, &ConnectionError{Err: err}
		}
		if resp.StatusCode < 400 {
			meta := ResponseMeta{
				Status:    resp.StatusCode,
				RequestID: resp.Header.Get("X-Kivora-Request-ID"),
				Attempts:  attempt + 1,
				Header:    resp.Header,
				RateLimit: rateLimitFrom(resp.Header),
			}
			return resp, meta, cancel, nil
		}
		raw, _ := io.ReadAll(resp.Body)
		resp.Body.Close()
		cancel()
		apiErr := parseAPIError(resp.StatusCode, raw, resp.Header)
		if attempt < rc.maxRetries && apiErr.shouldRetry() {
			if serr := sleep(ctx, backoff(attempt, apiErr.RetryAfter())); serr != nil {
				return nil, ResponseMeta{}, func() {}, serr
			}
			continue
		}
		return nil, ResponseMeta{}, func() {}, apiErr
	}
}

func parseAPIError(status int, raw []byte, h http.Header) *APIError {
	var env struct {
		Error struct {
			Message   string `json:"message"`
			Type      string `json:"type"`
			Code      string `json:"code"`
			RequestID string `json:"request_id"`
			Retryable *bool  `json:"retryable"`
		} `json:"error"`
	}
	_ = json.Unmarshal(raw, &env)
	msg := env.Error.Message
	if msg == "" {
		msg = strings.TrimSpace(string(raw))
	}
	if msg == "" {
		msg = http.StatusText(status)
	}
	rid := env.Error.RequestID
	if rid == "" {
		rid = h.Get("X-Kivora-Request-ID")
	}
	return &APIError{
		Status:    status,
		Code:      env.Error.Code,
		Type:      env.Error.Type,
		Message:   msg,
		RequestID: rid,
		Retryable: env.Error.Retryable,
		Headers:   h,
		Body:      raw,
	}
}

// doJSON sends a request and decodes the JSON answer into out.
func (c *Client) doJSON(ctx context.Context, method, path string, body, out any, opts []RequestOption) (ResponseMeta, error) {
	resp, meta, cancel, err := c.do(ctx, method, path, body, false, opts)
	if err != nil {
		return ResponseMeta{}, err
	}
	defer cancel()
	defer resp.Body.Close()
	if err := json.NewDecoder(resp.Body).Decode(out); err != nil {
		return meta, err
	}
	return meta, nil
}
