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
	ctx := context.Background()
	balance, err := client.Usage.Balance(ctx)
	if err != nil {
		log.Fatal(err)
	}
	fmt.Println("balance USD:", balance)
	models, err := client.Models.List(ctx, "")
	if err != nil {
		log.Fatal(err)
	}
	for _, m := range models {
		fmt.Println(m.ID, m.Pricing.Input, m.Pricing.Output)
	}
}
