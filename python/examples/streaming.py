from kivora import Kivora

client = Kivora()
with client.chat.stream(
    model="kivora:free", messages=[{"role": "user", "content": "Write a haiku about rivers."}]
) as s:
    for text in s.text_stream:
        print(text, end="", flush=True)
    print("\ncost USD:", s.get_final_completion().cost_usd)
