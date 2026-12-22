package main

import (
	"context"
	"fmt"
	"log"

	kivora "github.com/vyloxi/kivora-sdks/go"
)

func main() {
	client, err := kivora.NewClient()
	if err != nil {
		log.Fatal(err)
	}
	stream, err := client.Chat.Stream(context.Background(), &kivora.ChatRequest{
		Model:    "kivora:free",
		Messages: []kivora.Message{kivora.UserMessage("Write a haiku about rivers.")},
	})
	if err != nil {
		log.Fatal(err)
	}
	defer stream.Close()
	for stream.Next() {
		fmt.Print(stream.Chunk().Text())
	}
	if err := stream.Err(); err != nil {
		log.Fatal(err)
	}
	done, _ := stream.Completion()
	cost, _ := done.CostUSD()
	fmt.Println("\ncost USD:", cost)
}
