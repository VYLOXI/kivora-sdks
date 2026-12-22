import { Kivora } from "kivora";

const client = new Kivora();
const stream = await client.chat.stream({
  model: "kivora:free",
  messages: [{ role: "user", content: "Write a haiku about rivers." }],
});
for await (const text of stream.textStream()) process.stdout.write(text);
console.log("\ncost USD:", (await stream.finalCompletion()).costUsd);
