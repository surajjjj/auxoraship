// Small client for the Auxoraship API. Needs Node 18 or newer.
import { createHmac, randomUUID, timingSafeEqual } from "node:crypto";

export class AuxorashipError extends Error {
  constructor(status, p) { super(`${status} ${p?.code}: ${p?.detail}`); Object.assign(this, { status, code: p?.code, errors: p?.errors ?? [] }); }
}

export class Auxoraship {
  constructor(base, key) { this.base = base.replace(/\/$/, "") + "/v1"; this.key = key; }

  /** The same idempotency key is used for every try, so a repeated POST never happens twice. */
  async call(method, path, body, idempotencyKey = randomUUID()) {
    const headers = { Authorization: `Bearer ${this.key}`, Accept: "application/json", "Content-Type": "application/json" };
    if (method === "POST") headers["Idempotency-Key"] = idempotencyKey;
    for (let n = 0; ; n++) {
      let wait = 2 ** n;
      try {
        const r = await fetch(this.base + path, { method, headers, body: body && JSON.stringify(body), signal: AbortSignal.timeout(60_000) });
        const data = r.status === 204 ? null : await r.json();
        if (r.ok) return data;
        if (![429, 502, 503].includes(r.status) || n === 3) throw new AuxorashipError(r.status, data);
        wait = Number(r.headers.get("retry-after")) || wait;
      } catch (e) { if (e instanceof AuxorashipError || n === 3) throw e; }
      await new Promise((r) => setTimeout(r, wait * 1000));
    }
  }

  async waitForBooking(id, seconds = 60) {
    for (const end = Date.now() + seconds * 1000; ; await new Promise((r) => setTimeout(r, 2000))) {
      const s = await this.call("GET", `/shipments/${id}`);
      if (s.status !== "booking" || Date.now() > end) return s;
    }
  }
}

/** body: the raw text. In Express use express.raw({ type: "application/json" }). */
export function webhookIsReal(secret, headers, body) {
  if (Math.abs(Date.now() / 1000 - Number(headers["webhook-timestamp"])) > 300) return false;
  const want = Buffer.from("v1," + createHmac("sha256", Buffer.from(secret.replace(/^whsec_/, ""), "base64")).update(`${headers["webhook-id"]}.${headers["webhook-timestamp"]}.${body}`).digest("base64"));
  return (headers["webhook-signature"] ?? "").split(" ").some((s) => { const b = Buffer.from(s); return b.length === want.length && timingSafeEqual(b, want); });
}
