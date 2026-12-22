import kivora
from kivora import Kivora


@kivora.tool(
    description="Get the current weather for a city",
    parameters={"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]},
)
def get_weather(city: str):
    return {"city": city, "temp_c": 29, "sky": "cloudy"}


client = Kivora()
run = client.chat.run_tools(
    model="kivora:auto",
    messages=[{"role": "user", "content": "What is the weather in Douala?"}],
    tools=[get_weather],
)
print(run.text)
