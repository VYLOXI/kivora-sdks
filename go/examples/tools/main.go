package main

import (
	"context"
	"encoding/json"
	"fmt"
	"log"

	kivora "github.com/vyloxi/kivora-sdks/go"
)

func main() {
	client, err := kivora.NewClient()
	if err != nil {
		log.Fatal(err)
	}
	weather := kivora.Tool{
		Name:        "get_weather",
		Description: "Get the current weather for a city",
		Parameters: map[string]any{
			"type":       "object",
			"properties": map[string]any{"city": map[string]any{"type": "string"}},
			"required":   []string{"city"},
		},
		Run: func(ctx context.Context, args json.RawMessage) (any, error) {
			var a struct{ City string }
			if err := json.Unmarshal(args, &a); err != nil {
				return nil, err
			}
			return map[string]any{"city": a.City, "temp_c": 29, "sky": "cloudy"}, nil
		},
	}
	run, err := client.Chat.RunTools(context.Background(), &kivora.ChatRequest{
		Model:    "kivora:auto",
		Messages: []kivora.Message{kivora.UserMessage("What is the weather in Douala?")},
	}, []kivora.Tool{weather}, 5)
	if err != nil {
		log.Fatal(err)
	}
	fmt.Println(run.Completion.Text())
}
