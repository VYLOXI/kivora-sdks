package kivora

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"io"
	"sort"
	"strings"
)

// ChatChunk is one streamed chunk. Choices may be empty (the final usage chunk); that is normal.
type ChatChunk struct {
	ID      string
	Model   string
	Choices []ChunkChoice
	Usage   *Usage
	Kivora  *KivoraMeta
}

// ChunkChoice is the delta of one choice.
type ChunkChoice struct {
	Index          int
	Role           string
	Content        string
	ToolCallDeltas []ToolCallDelta
	FinishReason   string
}

// ToolCallDelta is a piece of a streamed tool call.
type ToolCallDelta struct {
	Index     int
	ID        string
	Name      string
	Arguments string
}

// Text is the text carried by this chunk, "" when none.
func (c *ChatChunk) Text() string {
	var b strings.Builder
	for _, ch := range c.Choices {
		b.WriteString(ch.Content)
	}
	return b.String()
}

type rawChunk struct {
	ID      string `json:"id"`
	Model   string `json:"model"`
	Choices []struct {
		Index        int             `json:"index"`
		Delta        json.RawMessage `json:"delta"`
		FinishReason *string         `json:"finish_reason"`
	} `json:"choices"`
	Usage  *Usage          `json:"usage"`
	Kivora *KivoraMeta     `json:"kivora"`
	Error  json.RawMessage `json:"error"`
}

type rawDelta struct {
	Role      string  `json:"role"`
	Content   *string `json:"content"`
	ToolCalls []struct {
		Index    *int   `json:"index"`
		ID       string `json:"id"`
		Function struct {
			Name      string `json:"name"`
			Arguments string `json:"arguments"`
		} `json:"function"`
	} `json:"tool_calls"`
}

// parseChunk decodes one event payload. It returns nil, nil for [DONE].
func parseChunk(payload, requestID string) (*ChatChunk, error) {
	p := strings.TrimSpace(payload)
	if p == "[DONE]" {
		return nil, nil
	}
	var raw rawChunk
	if err := json.Unmarshal([]byte(p), &raw); err != nil {
		return nil, &StreamError{Message: "malformed stream event: " + err.Error(), RequestID: requestID}
	}
	if len(raw.Error) > 0 && string(raw.Error) != "null" {
		var e struct {
			Message   string `json:"message"`
			Code      string `json:"code"`
			RequestID string `json:"request_id"`
		}
		_ = json.Unmarshal(raw.Error, &e)
		if e.RequestID == "" {
			e.RequestID = requestID
		}
		if e.Message == "" {
			e.Message = "stream error"
		}
		return nil, &StreamError{Message: e.Message, Code: e.Code, RequestID: e.RequestID}
	}
	chunk := &ChatChunk{ID: raw.ID, Model: raw.Model, Usage: raw.Usage, Kivora: raw.Kivora}
	for _, c := range raw.Choices {
		ch := ChunkChoice{Index: c.Index}
		if c.FinishReason != nil {
			ch.FinishReason = *c.FinishReason
		}
		// The API may send "delta": [] (an empty PHP array). Only a JSON object is a delta.
		d := strings.TrimSpace(string(c.Delta))
		if strings.HasPrefix(d, "{") {
			var rd rawDelta
			if err := json.Unmarshal(c.Delta, &rd); err == nil {
				ch.Role = rd.Role
				if rd.Content != nil {
					ch.Content = *rd.Content
				}
				for i, tc := range rd.ToolCalls {
					idx := i
					if tc.Index != nil {
						idx = *tc.Index
					}
					ch.ToolCallDeltas = append(ch.ToolCallDeltas, ToolCallDelta{
						Index: idx, ID: tc.ID, Name: tc.Function.Name, Arguments: tc.Function.Arguments,
					})
				}
			}
		}
		chunk.Choices = append(chunk.Choices, ch)
	}
	return chunk, nil
}

// ChatStream reads a streamed completion. Use it like bufio.Scanner:
//
//	for s.Next() { fmt.Print(s.Chunk().Text()) }
//	if err := s.Err(); err != nil { ... }
type ChatStream struct {
	// Meta has the request id and rate limit headers of the response.
	Meta ResponseMeta

	body   io.ReadCloser
	cancel context.CancelFunc
	rd     *bufio.Reader
	data   []string
	chunk  *ChatChunk
	err    error
	done   bool

	id, model string
	content   strings.Builder
	finish    string
	usage     *Usage
	kivora    *KivoraMeta
	tools     map[int]*ToolCall
}

// Stream starts a streaming completion. Always Close the stream.
func (s *ChatService) Stream(ctx context.Context, req *ChatRequest, opts ...RequestOption) (*ChatStream, error) {
	sctx, cancel := context.WithCancel(ctx)
	resp, meta, c2, err := s.c.do(sctx, "POST", "/chat/completions", req.body(true), true, opts)
	if err != nil {
		cancel()
		return nil, err
	}
	return &ChatStream{
		Meta:   meta,
		body:   resp.Body,
		cancel: func() { c2(); cancel() },
		rd:     bufio.NewReader(resp.Body),
		tools:  map[int]*ToolCall{},
	}, nil
}

// Next advances to the next chunk. It returns false at the end or on error (see Err).
func (s *ChatStream) Next() bool {
	for !s.done {
		payload, ok := s.nextEvent()
		if !ok {
			s.done = true
			return false
		}
		chunk, err := parseChunk(payload, s.Meta.RequestID)
		if err != nil {
			s.err, s.done = err, true
			return false
		}
		if chunk == nil {
			s.done = true
			return false
		}
		s.absorb(chunk)
		s.chunk = chunk
		return true
	}
	return false
}

// nextEvent returns the data of the next complete event.
func (s *ChatStream) nextEvent() (string, bool) {
	for {
		line, err := s.rd.ReadString('\n')
		if line != "" || err == nil {
			line = strings.TrimRight(line, "\r\n")
			switch {
			case line == "":
				if len(s.data) > 0 {
					out := strings.Join(s.data, "\n")
					s.data = nil
					return out, true
				}
			case strings.HasPrefix(line, ":"):
				// comment such as a keep alive
			default:
				name, value, _ := strings.Cut(line, ":")
				if name == "data" {
					s.data = append(s.data, strings.TrimPrefix(value, " "))
				}
			}
		}
		if err != nil {
			if !errors.Is(err, io.EOF) {
				s.err = &ConnectionError{Err: err}
			}
			if len(s.data) > 0 && s.err == nil {
				out := strings.Join(s.data, "\n")
				s.data = nil
				return out, true
			}
			return "", false
		}
	}
}

func (s *ChatStream) absorb(c *ChatChunk) {
	if c.ID != "" {
		s.id = c.ID
	}
	if c.Model != "" {
		s.model = c.Model
	}
	if c.Usage != nil {
		s.usage = c.Usage
	}
	if c.Kivora != nil {
		s.kivora = c.Kivora
	}
	for _, ch := range c.Choices {
		if ch.Index != 0 {
			continue
		}
		s.content.WriteString(ch.Content)
		if ch.FinishReason != "" {
			s.finish = ch.FinishReason
		}
		for _, td := range ch.ToolCallDeltas {
			t, ok := s.tools[td.Index]
			if !ok {
				t = &ToolCall{Type: "function"}
				s.tools[td.Index] = t
			}
			if td.ID != "" {
				t.ID = td.ID
			}
			t.Function.Name += td.Name
			t.Function.Arguments += td.Arguments
		}
	}
}

// Chunk is the current chunk, valid after Next returned true.
func (s *ChatStream) Chunk() *ChatChunk { return s.chunk }

// Err is the error that ended the stream, nil on a clean end.
func (s *ChatStream) Err() error { return s.err }

// Close releases the connection. After a Close you are billed only for what was produced.
func (s *ChatStream) Close() error {
	err := s.body.Close()
	s.cancel()
	return err
}

// Completion reads to the end (if needed) and returns the assembled completion, with usage and charge.
func (s *ChatStream) Completion() (*ChatCompletion, error) {
	for s.Next() {
	}
	if s.err != nil {
		return nil, s.err
	}
	msg := Message{Role: "assistant", Content: s.content.String()}
	if len(s.tools) > 0 {
		idx := make([]int, 0, len(s.tools))
		for i := range s.tools {
			idx = append(idx, i)
		}
		sort.Ints(idx)
		for _, i := range idx {
			msg.ToolCalls = append(msg.ToolCalls, *s.tools[i])
		}
		if s.content.Len() == 0 {
			msg.Content = nil
		}
	}
	return &ChatCompletion{
		ID:      s.id,
		Model:   s.model,
		Choices: []Choice{{Index: 0, Message: msg, FinishReason: s.finish}},
		Usage:   s.usage,
		Kivora:  s.kivora,
		Meta:    s.Meta,
	}, nil
}
