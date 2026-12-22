import { Kivora, tool } from "kivora";

const getWeather = tool({
  name: "get_weather",
  description: "Get the current weather for a city",
  parameters: { type: "object", properties: { city: { type: "string" } }, required: ["city"] },
  run: ({ city }) => ({ city, temp_c: 29, sky: "cloudy" }),
});

const client = new Kivora();
const run = await client.chat.runTools({
  model: "kivora:auto",
  messages: [{ role: "user", content: "What is the weather in Douala?" }],
  tools: [getWeather],
});
console.log(run.text);
