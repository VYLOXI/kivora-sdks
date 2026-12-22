import { createServer, type Server } from "node:http";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import type { AddressInfo } from "node:net";

const FIX = join(__dirname, "..", "..", "fixtures");
const DEFAULTS: Record<string, [number, string]> = {
  "POST /v1/chat/completions": [200, "chat_ok.json"],
  "POST /v1/embeddings": [200, "embeddings.json"],
  "POST /v1/images/generations": [200, "images.json"],
  "GET /v1/models": [200, "models.json"],
  "GET /v1/usage": [200, "usage.json"],
  "GET /v1/me": [200, "me.json"],
};

export interface Recorded {
  method: string;
  path: string;
  headers: Record<string, string | string[] | undefined>;
  body: any;
}

/** Local server that replays the shared fixtures. Queue scripted responses to test retries and errors. */
export class Mock {
  script: Array<[number, string, Record<string, string>]> = [];
  requests: Recorded[] = [];
  server!: Server;
  baseURL = "";

  queue(status: number, fixture: string, headers: Record<string, string> = {}): void {
    this.script.push([status, fixture, headers]);
  }

  async start(): Promise<void> {
    this.server = createServer((req, res) => {
      const chunks: Buffer[] = [];
      req.on("data", (c) => chunks.push(c));
      req.on("end", () => {
        const raw = Buffer.concat(chunks).toString();
        const path = (req.url ?? "").split("?")[0]!;
        this.requests.push({
          method: req.method!,
          path,
          headers: req.headers,
          body: raw ? JSON.parse(raw) : null,
        });
        const [status, fx, extra] =
          this.script.shift() ??
          ([...(DEFAULTS[`${req.method} ${path}`] ?? [404, "error_400.json"]), {}] as [
            number,
            string,
            Record<string, string>,
          ]);
        const data = readFileSync(join(FIX, fx));
        res.writeHead(status, {
          "Content-Type": fx.endsWith(".sse") ? "text/event-stream" : "application/json",
          "X-Kivora-Request-ID": "req_hdr",
          "X-RateLimit-Limit": "60",
          "X-RateLimit-Remaining": "59",
          "X-RateLimit-Reset": "12",
          ...extra,
        });
        res.end(data);
      });
    });
    await new Promise<void>((r) => this.server.listen(0, "127.0.0.1", r));
    this.baseURL = `http://127.0.0.1:${(this.server.address() as AddressInfo).port}/v1`;
  }

  async stop(): Promise<void> {
    await new Promise<void>((r) => this.server.close(() => r()));
  }
}
