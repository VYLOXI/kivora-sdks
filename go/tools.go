package kivora

import (
	"context"
	"encoding/json"
)

// ToolSpec is the wire description of a function.
type ToolSpec struct {
	Type     string       `json:"type"`
	Function ToolFunction `json:"function"`
}

// ToolFunction names a function and describes its parameters (a JSON schema).
type ToolFunction struct {
	Name        string         `json:"name"`
	Description string         `json:"description,omitempty"`
	Parameters  map[string]any `json:"parameters,omitempty"`
}

// Tool is a function the model may call, with the code that runs it.
type Tool struct {
	Name        string
	Description string
	// Parameters is a JSON schema object.
	Parameters map[string]any
	// Run receives the raw JSON arguments and returns a value that is sent back as JSON.
	Run func(ctx context.Context, args json.RawMessage) (any, error)
}

// Spec converts the tool to its wire form.
func (t Tool) Spec() ToolSpec {
	p := t.Parameters
	if p == nil {
		p = map[string]any{"type": "object", "properties": map[string]any{}}
	}
	return ToolSpec{Type: "function", Function: ToolFunction{Name: t.Name, Description: t.Description, Parameters: p}}
}

// ToolSpecs converts tools to wire form.
func ToolSpecs(tools []Tool) []ToolSpec {
	out := make([]ToolSpec, len(tools))
	for i, t := range tools {
		out[i] = t.Spec()
	}
	return out
}
