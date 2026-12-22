import { Kivora } from "kivora";

const client = new Kivora(); // reads KIVORA_API_KEY
const reply = await client.chat.create({
  model: "kivora:free",
  messages: [{ role: "user", content: "Say hello in three languages." }],
});
console.log(reply.text);
console.log("cost USD:", reply.costUsd, "request:", reply.requestId);
