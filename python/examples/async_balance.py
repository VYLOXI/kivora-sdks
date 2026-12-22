import asyncio

from kivora import AsyncKivora


async def main() -> None:
    async with AsyncKivora() as client:
        print("balance USD:", await client.usage.balance())
        for m in (await client.models.list()).data[:5]:
            print(m.id, m.pricing.input, m.pricing.output)


asyncio.run(main())
