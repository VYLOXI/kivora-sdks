package kivora

import (
	"encoding/json"
	"net/http"
	"strconv"
)

// ResponseMeta holds HTTP level facts about a response.
type ResponseMeta struct {
	Status    int
	RequestID string
	Attempts  int
	Header    http.Header
	RateLimit RateLimit
}

// RateLimit is read from the X-RateLimit-* headers. -1 means absent.
type RateLimit struct {
	Limit        int
	Remaining    int
	ResetSeconds float64
}

func rateLimitFrom(h http.Header) RateLimit {
	pick := func(a, b string) string {
		if v := h.Get(a); v != "" {
			return v
		}
		return h.Get(b)
	}
	rl := RateLimit{Limit: -1, Remaining: -1, ResetSeconds: -1}
	if v, err := strconv.Atoi(pick("X-RateLimit-Limit", "X-RateLimit-Limit-Requests")); err == nil {
		rl.Limit = v
	}
	if v, err := strconv.Atoi(pick("X-RateLimit-Remaining", "X-RateLimit-Remaining-Requests")); err == nil {
		rl.Remaining = v
	}
	if v, err := strconv.ParseFloat(pick("X-RateLimit-Reset", "X-RateLimit-Reset-Requests"), 64); err == nil {
		rl.ResetSeconds = v
	}
	return rl
}

// Message is one chat message. Content is a string or a []ContentPart.
type Message struct {
	Role       string     `json:"role"`
	Content    any        `json:"content"`
	ToolCalls  []ToolCall `json:"tool_calls,omitempty"`
	ToolCallID string     `json:"tool_call_id,omitempty"`
}

// ContentPart is a piece of multimodal content.
type ContentPart struct {
	Type     string    `json:"type"`
	Text     string    `json:"text,omitempty"`
	ImageURL *ImageURL `json:"image_url,omitempty"`
}

// ImageURL is an http URL or a base64 data URL.
type ImageURL struct {
	URL string `json:"url"`
}

// SystemMessage builds a system message.
func SystemMessage(text string) Message { return Message{Role: "system", Content: text} }

// UserMessage builds a user message.
func UserMessage(text string) Message { return Message{Role: "user", Content: text} }

// AssistantMessage builds an assistant message.
func AssistantMessage(text string) Message { return Message{Role: "assistant", Content: text} }

// UserMessageWithImages builds a user message with text and image URLs.
func UserMessageWithImages(text string, urls ...string) Message {
	parts := []ContentPart{{Type: "text", Text: text}}
	for _, u := range urls {
		parts = append(parts, ContentPart{Type: "image_url", ImageURL: &ImageURL{URL: u}})
	}
	return Message{Role: "user", Content: parts}
}

// ToolResultMessage is the answer to a tool call.
func ToolResultMessage(toolCallID, content string) Message {
	return Message{Role: "tool", Content: content, ToolCallID: toolCallID}
}

// Text returns the content when it is a plain string.
func (m Message) Text() string {
	s, _ := m.Content.(string)
	return s
}

// ToolCall is a function call requested by the model.
type ToolCall struct {
	ID       string       `json:"id"`
	Type     string       `json:"type"`
	Function FunctionCall `json:"function"`
}

// FunctionCall holds the function name and its JSON arguments.
type FunctionCall struct {
	Name      string `json:"name"`
	Arguments string `json:"arguments"`
}

// DecodeArguments unmarshals the JSON arguments into v.
func (t ToolCall) DecodeArguments(v any) error {
	if t.Function.Arguments == "" {
		return json.Unmarshal([]byte("{}"), v)
	}
	return json.Unmarshal([]byte(t.Function.Arguments), v)
}

// Routing is the Kivora routing object.
type Routing struct {
	Strategy string    `json:"strategy,omitempty"`
	Fallback *bool     `json:"fallback,omitempty"`
	MaxPrice *MaxPrice `json:"max_price,omitempty"`
	Require  []string  `json:"require,omitempty"`
	Region   string    `json:"region,omitempty"`
}

// MaxPrice is in USD per million tokens.
type MaxPrice struct {
	Input  float64 `json:"input"`
	Output float64 `json:"output"`
}

// Bool returns a pointer, for optional boolean fields.
func Bool(b bool) *bool { return &b }

// Float returns a pointer, for optional number fields.
func Float(f float64) *float64 { return &f }

// Int returns a pointer, for optional integer fields.
func Int(i int) *int { return &i }

// Usage counts tokens.
type Usage struct {
	PromptTokens     int `json:"prompt_tokens"`
	CompletionTokens int `json:"completion_tokens"`
	TotalTokens      int `json:"total_tokens"`
}

// Decimal is a number the API may send as a JSON number or as a string.
type Decimal float64

// UnmarshalJSON accepts 0.5 and "0.5".
func (d *Decimal) UnmarshalJSON(b []byte) error {
	if string(b) == "null" {
		return nil
	}
	if len(b) > 0 && b[0] == '"' {
		var s string
		if err := json.Unmarshal(b, &s); err != nil {
			return err
		}
		f, err := strconv.ParseFloat(s, 64)
		if err != nil {
			return err
		}
		*d = Decimal(f)
		return nil
	}
	var f float64
	if err := json.Unmarshal(b, &f); err != nil {
		return err
	}
	*d = Decimal(f)
	return nil
}

// KivoraMeta is the "kivora" block added to responses.
type KivoraMeta struct {
	RequestID   string   `json:"request_id"`
	ChargeUSD   *Decimal `json:"charge_usd"`
	Cached      bool     `json:"cached"`
	LatencyMS   int      `json:"latency_ms"`
	RoutingMode string   `json:"routing_mode"`
}

// Choice is one answer.
type Choice struct {
	Index        int     `json:"index"`
	Message      Message `json:"message"`
	FinishReason string  `json:"finish_reason"`
}

// ChatCompletion is a full answer.
type ChatCompletion struct {
	ID      string       `json:"id"`
	Model   string       `json:"model"`
	Created int64        `json:"created"`
	Choices []Choice     `json:"choices"`
	Usage   *Usage       `json:"usage,omitempty"`
	Kivora  *KivoraMeta  `json:"kivora,omitempty"`
	Meta    ResponseMeta `json:"-"`
}

// Text is the content of the first choice.
func (c *ChatCompletion) Text() string {
	if len(c.Choices) == 0 {
		return ""
	}
	return c.Choices[0].Message.Text()
}

// ToolCalls are the tool calls of the first choice.
func (c *ChatCompletion) ToolCalls() []ToolCall {
	if len(c.Choices) == 0 {
		return nil
	}
	return c.Choices[0].Message.ToolCalls
}

// FinishReason of the first choice.
func (c *ChatCompletion) FinishReason() string {
	if len(c.Choices) == 0 {
		return ""
	}
	return c.Choices[0].FinishReason
}

// Message is the assistant message, ready to append to the history.
func (c *ChatCompletion) Message() Message {
	if len(c.Choices) == 0 {
		return Message{Role: "assistant"}
	}
	return c.Choices[0].Message
}

// RequestID is the Kivora request id.
func (c *ChatCompletion) RequestID() string {
	if c.Kivora != nil && c.Kivora.RequestID != "" {
		return c.Kivora.RequestID
	}
	return c.Meta.RequestID
}

// CostUSD is the exact charge, when the API reports it.
func (c *ChatCompletion) CostUSD() (float64, bool) {
	if c.Kivora == nil || c.Kivora.ChargeUSD == nil {
		return 0, false
	}
	return float64(*c.Kivora.ChargeUSD), true
}

// DecodeJSON parses the answer as JSON (use with JSON mode).
func (c *ChatCompletion) DecodeJSON(v any) error {
	return json.Unmarshal([]byte(c.Text()), v)
}

// Capabilities of a model.
type Capabilities struct {
	Streaming bool `json:"streaming"`
	Tools     bool `json:"tools"`
	JSONMode  bool `json:"json_mode"`
	Reasoning bool `json:"reasoning"`
	Vision    bool `json:"vision"`
}

// Pricing is USD per million tokens.
type Pricing struct {
	Input  float64 `json:"input"`
	Output float64 `json:"output"`
}

// Model is one catalog entry.
type Model struct {
	ID              string       `json:"id"`
	OwnedBy         string       `json:"owned_by"`
	Name            string       `json:"name"`
	Category        string       `json:"category"`
	ContextLength   int          `json:"context_length"`
	MaxOutputTokens int          `json:"max_output_tokens"`
	Capabilities    Capabilities `json:"capabilities"`
	Pricing         Pricing      `json:"pricing"`
	Description     string       `json:"description"`
}

// IsFree is true when both prices are zero.
func (m Model) IsFree() bool { return m.Pricing.Input == 0 && m.Pricing.Output == 0 }

// EstimateCost is the USD cost at the listed price.
func (m Model) EstimateCost(inputTokens, outputTokens int) float64 {
	return (float64(inputTokens)*m.Pricing.Input + float64(outputTokens)*m.Pricing.Output) / 1_000_000
}

// Wallet balances in USD.
type Wallet struct {
	AvailableUSD float64 `json:"available_usd"`
	ReservedUSD  float64 `json:"reserved_usd"`
}

// ModelUsage is spend per model.
type ModelUsage struct {
	Model       string `json:"model"`
	Requests    int    `json:"requests"`
	ChargeMicro int64  `json:"charge_micro"`
}

// UsageReport is the /usage answer.
type UsageReport struct {
	PeriodDays   int          `json:"period_days"`
	Requests     int          `json:"requests"`
	InputTokens  int          `json:"input_tokens"`
	OutputTokens int          `json:"output_tokens"`
	ChargedUSD   float64      `json:"charged_usd"`
	Wallet       Wallet       `json:"wallet"`
	ByModel      []ModelUsage `json:"by_model"`
	Meta         ResponseMeta `json:"-"`
}

// BalanceUSD is the spendable wallet balance.
func (u *UsageReport) BalanceUSD() float64 { return u.Wallet.AvailableUSD }

// EmbeddingRequest asks for vectors.
type EmbeddingRequest struct {
	Model string   `json:"model"`
	Input []string `json:"input"`
}

// Embedding is one vector.
type Embedding struct {
	Index     int       `json:"index"`
	Embedding []float64 `json:"embedding"`
}

// EmbeddingResponse is the /embeddings answer.
type EmbeddingResponse struct {
	Data   []Embedding  `json:"data"`
	Model  string       `json:"model"`
	Usage  *Usage       `json:"usage,omitempty"`
	Kivora *KivoraMeta  `json:"kivora,omitempty"`
	Meta   ResponseMeta `json:"-"`
}

// ImageRequest asks for images.
type ImageRequest struct {
	Model  string `json:"model"`
	Prompt string `json:"prompt"`
	N      int    `json:"n,omitempty"`
}

// Image is one generated image.
type Image struct {
	URL           string `json:"url"`
	B64JSON       string `json:"b64_json"`
	RevisedPrompt string `json:"revised_prompt"`
}

// ImageResponse is the /images/generations answer.
type ImageResponse struct {
	Created int64        `json:"created"`
	Data    []Image      `json:"data"`
	Kivora  *KivoraMeta  `json:"kivora,omitempty"`
	Meta    ResponseMeta `json:"-"`
}

// Account is the /me answer.
type Account struct {
	Organization string `json:"organization"`
	User         *struct {
		Name  string `json:"name"`
		Email string `json:"email"`
	} `json:"user"`
	Features map[string]any `json:"features"`
}
