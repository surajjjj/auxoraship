// A new company, from sign-up to a finished return, by clicking in the panel. Only the test courier is used.
// Use: node tests/journey.cjs http://localhost:3000 [output folder]
const { chromium } = require("playwright");
const [base, out] = process.argv.slice(2);
(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME || "/usr/bin/google-chrome", args: ["--no-sandbox"] });
  const page = await (await browser.newContext({ ignoreHTTPSErrors: !!process.env.LOCAL_TLS, viewport: { width: 1366, height: 900 } })).newPage(); page.setDefaultTimeout(12000);
  const bad = []; let at = "";
  page.on("pageerror", (e) => bad.push(`${at}: ${e.message.slice(0, 300)}`));
  page.on("response", async (r) => { if (r.status() >= 400) bad.push(`${at}: ${r.status()} ${r.request().method()} ${r.url().replace(base, "")} ${(await r.text().catch(() => "")).slice(0, 300)}`); });
  let n = 0; const step = async (name, f) => { at = name; try { await f(); console.log(`ok   ${name}`); } catch (e) { console.log(`FAIL ${name}: ${e.message.split("\n").slice(0, 6).join(" | ").slice(0, 700)}`); throw e; } finally { if (out) await page.screenshot({ path: `${out}/j${String(++n).padStart(2, "0")}.png` }); } };
  const top = () => page.locator("dialog[open], .modal").last();
  const put = (l, v, box = page) => box.getByLabel(l, { exact: false }).first().fill(v);
  const press = (name, box = page) => box.getByRole("button", { name, exact: true }).first().click();
  const go = (p) => page.goto(`${base}/${p}`, { waitUntil: "networkidle" });
  const said = (t) => page.getByText(t).first().waitFor();
  const address = async (box, f) => { for (const [k, v] of f) { const el = box.getByLabel(k, { exact: false }).first(); if ((await el.evaluate((e) => e.tagName)) === "SELECT") await el.selectOption({ label: v }); else await el.fill(v); } };
  const WAREHOUSE = [["Name", "Pune warehouse"], ["Short code", "PNQ1"], ["Contact person", "Ravi Kumar"], ["Phone", "9812345678"], ["Address", "Plot 5, MIDC Road, Bhosari"], ["Pincode", "411026"], ["City", "Pune"], ["State", "Maharashtra"]];
  const BUYER = [["Name", "Asha Rao"], ["Phone", "9811112222"], ["House, street and area", "Flat 12, Lake View Apartments, MG Road"], ["Pincode", "560001"], ["City", "Bengaluru"], ["State", "Karnataka"]];
  const id = Date.now().toString(36);
  try {
    await step("sign up", async () => { await go("register"); await put("Company name", "Journey Store"); await put("Your name", "Journey Owner"); await put("Email", `journey-${id}@example.com`); await page.locator('input[type="password"]').first().fill("journey-password-1"); await press("Create account"); await page.waitForURL(/overview/); await said("Get ready to ship"); });
    await step("add a warehouse", async () => { await go("warehouse"); await press("New warehouse"); await address(top(), WAREHOUSE); await press("Save", top()); await said("The warehouse is saved"); });
    await step("add a product", async () => { await go("inventory?tab=products"); await press("New product"); const m = top(); await put("Name", "Blue kurta", m); await put("HSN code", "6109", m); await put("GST", "5", m); await m.getByLabel(/SKU/).first().fill("KURTA-B"); await press("Save", m); await said("The product is saved"); });
    await step("connect the test courier", async () => { await go("integrations?tab=catalogue&kind=courier"); await page.locator(".tile", { hasText: "Only for tests" }).getByRole("button", { name: "Connect" }).click(); await press("Connect and test", top()); await said("is connected"); });
    await step("write an order", async () => { await go("orders"); await press("New order"); const m = top(); await put("Order number", "J-1", m); await m.getByLabel("Payment").first().selectOption("cod"); await address(m, BUYER); const it = m.locator(".rowline").last(); const i = it.locator("input"); await i.nth(0).fill("KURTA-B"); await i.nth(1).fill("Blue kurta"); await i.nth(2).fill("2"); await i.nth(3).fill("750"); await press("Save order", m); await said("Order J-1 is saved"); });
    await step("compare prices and book", async () => { await page.getByRole("button", { name: "Ship", exact: true }).last().click(); await press("Compare prices", top()); await said("Advised"); await press("Book this courier", top()); await said(/is booked\. AWB/); });
    await step("open the shipment", async () => { await go("shipments"); await page.locator("tbody tr").first().click(); await page.getByRole("button", { name: "Test scan" }).waitFor(); });
    for (const s of ["picked_up", "out_for_delivery", "ndr"]) await step(`test scan ${s}`, async () => { await press("Test scan"); await top().getByLabel("The courier says").selectOption(s); await press("Add scan", top()); await page.waitForTimeout(900); });
    await step("answer the NDR", async () => { await go("ndr"); await page.locator("tbody tr").first().click(); await page.waitForTimeout(800); });
    await step("test scan delivered", async () => { await go("shipments"); await page.locator("tbody tr").first().click(); await press("Test scan"); await top().getByLabel("The courier says").selectOption("delivered"); await press("Add scan", top()); await page.waitForTimeout(900); });
    await step("use an automation idea", async () => { await go("automation"); await press("Use this"); await press("Save", top()); await said("The rule is saved"); await press("Switch on"); await page.locator(".chip", { hasText: "Active" }).waitFor(); });
    await step("show a report and make its file", async () => { await go("reports"); await press("Show"); await press("Make the CSV file"); await page.getByRole("link", { name: "Download" }).waitFor(); });
    await step("ask a question", async () => { await go("insights"); await press("आज के ऑर्डर"); await said("Counted from your own records"); });
    await step("make an API key", async () => { await go("settings?tab=api"); await press("New app"); await put("Name", "My website", top()); await press("Save", top()); await press("New key"); await press("Make the key", top()); await said("Your new API key"); await page.keyboard.press("Escape"); await said("Never used"); });
    await step("add a webhook", async () => { await go("webhooks"); await press("New webhook"); await put("Your address", "https://example.com/hook", top()); await top().getByLabel("Everything").check(); await press("Save", top()); await said("Signing secret"); });
    await step("change shipping settings", async () => { await go("settings?tab=shipping"); await put("Weight (g)", "450"); await press("Save"); await said("Saved"); });
    await step("invite a person", async () => { await go("team"); await press("Invite"); await put("Email", `helper-${id}@example.com`, top()); await top().getByLabel("Role").selectOption("operations"); await press("Make the invitation", top()); await said(/invitation is sent|Send this link yourself/); });
    await step("make a connector", async () => { await go("integrations?tab=builder"); await press("New connector"); await put("Name", "My courier", top()); await top().getByLabel("Type").selectOption("courier"); await press("Continue", top()); await put("Base address", "https://api.example.com", top()); await top().getByLabel("Sample answer").fill('{"success": true, "awb": "ABC123"}'); await press("Try", top()); await said("ABC123"); await press("Save version", top()); await said("The version is saved"); await page.locator("tbody").getByRole("button", { name: "Connect" }).waitFor(); });
    await step("start two-step sign-in", async () => { await go("security"); await press("Set it up"); await page.getByAltText("QR code for the authenticator app").waitFor(); });
  } catch { /* the step already said what failed */ process.exitCode = 1; }
  if (bad.length) { console.log("Problems:\n" + [...new Set(bad)].join("\n")); process.exitCode = 1; }
  await browser.close();
})();
