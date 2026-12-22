from kivora import Kivora

client = Kivora()
reply = client.chat.create(
    model="kivora:free", messages=[{"role": "user", "content": "Say hello in three languages."}]
)
print(reply.text)
print("cost USD:", reply.cost_usd, "request:", reply.request_id)
