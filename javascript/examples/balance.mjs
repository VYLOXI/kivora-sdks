import { Kivora } from "kivora";

const client = new Kivora();
console.log("balance USD:", await client.usage.balance());
for (const m of (await client.models.list()).slice(0, 5))
  console.log(m.id, m.pricing.input, m.pricing.output);
