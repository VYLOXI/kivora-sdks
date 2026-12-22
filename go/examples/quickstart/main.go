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
	fmt.Println(reply.Text())
	fmt.Println("cost USD:", cost, "request:", reply.RequestID())
}
