// Opens every screen in a real browser and reports script errors, failed calls and sideways overflow.
// Use: node tests/smoke.cjs http://localhost:3000 email password [output folder] [only this path]
const { chromium } = require("playwright");
const [base, email, password, out, only] = process.argv.slice(2);
const screens = ["overview", "orders", "shipments", "pickups", "pickups?tab=manifests", "couriers", "couriers?tab=rules", "couriers?tab=services", "couriers?tab=cards", "tracking", "pack", "ndr", "rto", "returns", "warehouse", "warehouse?tab=transfers", "warehouse?tab=purchases", "warehouse?tab=vendors", "inventory", "inventory?tab=movements", "inventory?tab=products", "cod", "finance", "finance?tab=weight", "finance?tab=disputes", "finance?tab=wallets", "finance?tab=refunds", "finance?tab=ledger", "invoices", "reconciliation", "automation", "automation?tab=runs", "reports", "insights", "integrations", "imports", "team", "permissions", "settings", "settings?tab=company", "settings?tab=builder", "settings?tab=sources", "settings?tab=webhooks", "settings?tab=webhooks&part=deliveries", "settings?tab=webhooks&part=log", "settings?tab=shipping", "settings?tab=messages", "settings?tab=api", "settings?tab=apps", "settings?tab=privacy", "settings?tab=audit", "security"].filter((s) => !only || s.startsWith(only));
(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME || "/usr/bin/google-chrome", args: ["--no-sandbox"] });
  const first = await browser.newContext({ ignoreHTTPSErrors: !!process.env.LOCAL_TLS }); const p = await first.newPage();
  await p.goto(`${base}/login`); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', password);
  await p.click('button[type="submit"], form button.main'); await p.waitForURL(/overview|companies/, { timeout: 15000 });
  const state = await first.storageState(); let bad = 0;
  for (const [name, viewport] of [["desktop", { width: 1366, height: 800 }], ["phone", { width: 390, height: 800 }]]) {
    const queue = [...screens];
    await Promise.all([1, 2, 3, 4].map(async () => {
      const ctx = await browser.newContext({ ignoreHTTPSErrors: !!process.env.LOCAL_TLS, storageState: state, viewport });
      for (let s; (s = queue.shift()); ) {
        const page = await ctx.newPage(); const errors = [];
        page.on("pageerror", (e) => errors.push(`script: ${e.message.slice(0, 300)}`));
        page.on("console", (m) => m.type() === "error" && errors.push(`console: ${m.text().slice(0, 300)}`));
        page.on("response", (r) => r.status() >= 400 && errors.push(`${r.status()} ${r.url().replace(base, "")}`));
        await page.goto(`${base}/${s}`, { waitUntil: "networkidle" }).catch((e) => errors.push(e.message.split("\n")[0]));
        const wide = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
        if (wide > 1) errors.push(`${wide}px wider than the window`);
        if (out) await page.screenshot({ path: `${out}/${name}-${s.replace(/\W+/g, "-")}.png` });
        if (errors.length) { bad++; console.log(`${name} /${s}\n   ${[...new Set(errors)].join("\n   ")}`); }
        await page.close();
      }
    }));
  }
  console.log(`${screens.length} screens, 2 sizes, ${bad} with problems`); await browser.close(); process.exit(bad ? 1 : 0);
})().catch((e) => { console.error(e.message); process.exit(2); });
