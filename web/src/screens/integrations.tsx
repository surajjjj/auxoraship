"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { label, time, today } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Face, Act, Button, Card, Chip, Copy, Drawer, Empty, Head, KV, Load, Modal, Note, Skeleton, form, open, toast, useUrl, type Field } from "@/ui/kit";
import { DataTable, chipCol } from "@/ui/table";

const site = (x: Row) => x.code === "woocommerce" ? "your own store" : x.name.replace(" marketplace orders", "");
const KIND: Record<string, string> = { channel: "Store", courier: "Courier", service: "Service" };
const say = (r: Row) => open((close) => <Modal title={r.succeeded ? "The connection works" : "The connection does not work"} onClose={close} foot={<Button kind="main" onClick={close}>Close</Button>}><Checks list={r.checks} /></Modal>);
const Checks = ({ list }: { list: Row[] }) => <ul className="steps">{list.map((c, i) => <li key={i} className={c.passed ? "done" : ""}><span>{c.passed ? "✓" : "!"}</span><span><b>{c.name}</b><br />{c.message}</span></li>)}</ul>;
const toField = (f: Row): Field => ({ name: `credentials.${f.key}`, label: f.label, type: f.type === "password" ? "password" : f.type === "select" ? "select" : f.type === "textarea" ? "area" : "text", options: Array.isArray(f.options) ? f.options.map((o: string | [string, string]) => (Array.isArray(o) ? o : [o, label(o)])) : f.options ? Object.entries(f.options) : undefined, required: f.required, help: f.help });
const clean = (v: Row) => Object.fromEntries(Object.entries(v.credentials ?? {}).filter(([, x]) => x !== null && x !== ""));

/** Pastes the keys once. Name, first import date and warehouse get sensible values and can be changed later. */
async function withKeys(c: Row, done: (id: string) => void) {
  const custom = !!c.latest_version || c.accounts !== undefined; const test = c.code === "test_courier";
  const info = await api(custom ? `custom-connectors/${c.id}` : `connectors/${c.code}`);
  const save = (v: Row) => api("integrations", "POST", { label: c.name, credentials: clean(v), ...(custom ? { custom_connector_id: c.id } : { connector_code: c.code }), environment: test ? "sandbox" : "live" });
  const after = (a: Row) => { toast(a.status === "active" ? `${a.label} is connected` : a.last_error ?? "The login did not work", a.status === "active" ? "ok" : "bad"); done(a.id); };
  if (!info.fields.length) return after(await save({}));
  form({ title: `Connect ${c.name}`, button: "Connect", intro: <>{c.access_note && <p>{c.access_note}</p>}{c.docs_url && <p><a href={c.docs_url} target="_blank" rel="noreferrer">Official document</a></p>}<p className="muted">Paste this once. It is checked at once, encrypted, and never shown again.</p></>, fields: info.fields.map(toField), submit: save, done: after });
}

/** Sends the browser to the provider to sign in there. It comes back to /connect/callback. */
async function signIn(code: string, name: string, ask: Row | null, integration_id?: string) {
  const go = async (v: Row) => { const r = await api("connect/start", "POST", { connector_code: code, integration_id, ...v }, true); location.assign(r.url); await new Promise(() => {}); };
  if (!ask) return go({});
  form({ title: `Connect ${name}`, button: `Continue to ${name}`, intro: <p>You sign in at {name} and press Allow there. No key to copy.</p>, fields: [{ ...toField(ask), name: ask.key }], submit: go });
}

const SECTIONS: [string, string, string, (c: Row) => boolean][] = [
  ["Stores", "Orders come in by themselves, and the AWB goes back.", "stores", (c) => c.kind === "channel"],
  ["Couriers", "Your own courier accounts. Bookings go straight to the courier.", "couriers", (c) => c.kind === "courier"],
  ["SMS, WhatsApp and email", "Messages to your buyers. Choose the moments and texts under Messages to buyers.", "messages", (c) => ["msg91", "whatsapp_cloud", "smtp"].includes(c.code)],
  ["Other services", "GST e-invoices and files from your own server.", "services", (c) => c.kind === "service" && !["msg91", "whatsapp_cloud", "smtp"].includes(c.code)],
];
const what = (x: Row) => open((close) => <Modal title={`What ${x.name} can do`} wide onClose={close}><p className="muted" style={{ marginBottom: 10 }}>Read from the official document. &quot;Works&quot; means the code follows the document; the first real account still confirms it.</p><table className="mini"><tbody>{x.capabilities.map((p: Row) => <tr key={p.capability}><td>{p.label}</td><td><Chip s={p.support} /></td><td>{p.notes}{p.evidence_url && <> <a href={p.evidence_url} target="_blank" rel="noreferrer">Source</a></>}</td></tr>)}</tbody></table></Modal>);

/** Everything that connects this company to the outside, in one place. */
export function Connections() {
  const url = useUrl(); const me = useMe(); const w = me.can("integrations:write"); const c = useGet("connectors?limit=200"); const a = useGet("integrations?limit=200"); const show = (id: string) => url.set({ id });
  const Tile = ({ x, mine }: { x: Row; mine: Row[] }) => { const one = x.one_click?.ready; return <div className="tile">
    <div className="tile-head"><span className="who"><Face name={x.name} /><b>{x.name}</b></span><Chip t={x.code === "test_courier" ? "warn" : mine.some((m) => m.status === "active") ? "ok" : mine.length ? "bad" : "mute"}>{x.code === "test_courier" ? "Only for tests" : mine.some((m) => m.status === "active") ? "Connected" : mine.length ? "Not working" : one ? "One click" : "Paste the key once"}</Chip></div>
    {mine.length ? <ul className="mine">{mine.map((m) => <li key={m.id}><span><b>{m.label}</b>{m.status !== "active" && <> <Chip s={m.status} /></>}{m.last_error && <small className="bad-text">{m.last_error}</small>}</span><Button small onClick={() => show(m.id)}>Manage</Button></li>)}</ul> : <p>{one ? `You sign in at ${site(x)} and press Allow. No key to copy.` : x.access_note}</p>}
    <div className="actions">{w && <Act small kind={mine.length ? "plain" : "main"} run={() => one ? signIn(x.code, x.name, x.one_click.ask) : withKeys(x, show)}>{mine.length ? "Add another" : "Connect"}</Act>}{w && one && !mine.length && <Act small kind="link" run={() => withKeys(x, show)}>Use keys instead</Act>}<Button small kind="link" onClick={() => what(x)}>What it can do</Button></div></div>; };
  return <><Load of={c}>{(d) => <Load of={a}>{(acc) => { const of = (x: Row) => acc.data.filter((m: Row) => m.connector_code === x.code); return <>
    {SECTIONS.map(([title, sub, id, is]) => { const list = d.data.filter(is); const can = list.filter((x: Row) => x.can_connect || of(x).length).sort((p: Row, q: Row) => Number(p.code === "test_courier") - Number(q.code === "test_courier") || of(q).length - of(p).length || Number(!!q.one_click?.ready) - Number(!!p.one_click?.ready)); const not = list.filter((x: Row) => !can.includes(x));
      return <section key={id} id={id} className="group"><h2>{title}</h2><p className="muted">{sub}</p><div className="cards">{can.map((x: Row) => <Tile key={x.id} x={x} mine={of(x)} />)}</div>
        {not.length > 0 && <details><summary>Not possible yet: {not.map((x: Row) => x.name).join(", ")}</summary><ul>{not.map((x: Row) => <li key={x.id}><b>{x.name}</b>: {x.access_note}</li>)}</ul></details>}</section>; })}
    <Own accounts={acc.data.filter((m: Row) => m.connector_code === "custom")} show={show} />
    <details className="group"><summary>All connections in one list, also the disconnected ones</summary><Accounts /></details></>; }}</Load>}</Load>
    {url.get("id") && <Account key={url.get("id")} id={url.get("id")} close={() => url.set({ id: null })} />}</>;
}
function Own({ accounts, show }: { accounts: Row[]; show: (id: string) => void }) {
  const me = useMe(); const cards: [string, string, string, string][] = [["API keys", "Your website, app or ERP sends orders and reads tracking with a key.", "api", "admin:read"], ["Webhooks", "Auxoraship tells your own systems when something happens.", "webhooks", "webhooks:read"], ["Connected apps", "Apps of other companies that you allow to use your data.", "apps", "admin:read"], ["Integration builder", "Connect a store or courier that is not in this list, without writing code.", "builder", "integrations:read"], ["Order sources", "Which warehouse each store ships from.", "sources", "integrations:read"]];
  return <section id="own" className="group"><h2>Your own APIs</h2><p className="muted">For your own website and systems.</p><div className="cards">{cards.filter((c) => me.can(c[3])).map(([t, s, tab]) => <div key={tab} className="tile"><b>{t}</b><p>{s}</p>{tab === "builder" && accounts.length > 0 && <ul className="mine">{accounts.map((m) => <li key={m.id}><span><b>{m.label}</b> <Chip s={m.status} /></span><Button small onClick={() => show(m.id)}>Manage</Button></li>)}</ul>}<div className="actions"><Link className="btn small" href={`/settings?tab=${tab}`}>Open</Link></div></div>)}</div></section>;
}
function Accounts() {
  const url = useUrl();
  return <DataTable screen="integrations" endpoint="integrations" onRow={(r) => url.set({ id: r.id })} filters={[{ key: "kind", label: "Type", options: [["channel", "Stores"], ["courier", "Couriers"], ["service", "Services"]] }, { key: "status", label: "Status", options: [["active", "Working"], ["error", "Not working"], ["disabled", "Off"], ["revoked", "Disconnected"]] }]} columns={[{ key: "label", label: "Name", cell: (r) => <><b>{r.label}</b><small>{r.connector_name}</small></> }, { key: "kind", label: "Type", get: (r) => KIND[r.kind] }, { key: "environment", label: "Use", get: (r) => r.environment === "sandbox" ? "Test" : "Live" }, chipCol(), { key: "last_success_at", label: "Last worked", get: (r) => time(r.last_success_at) }, { key: "last_error", label: "Problem", cell: (r) => r.last_error ? <span className="bad-text">{r.last_error}</span> : "–" }]} empty={<Empty title="Nothing is connected yet" />} />;
}

/** The provider sends the browser back here after the person pressed Allow. */
export function Returned() {
  const q = useSearchParams(); const router = useRouter(); const [err, setErr] = useState(""); const once = useRef(false);
  useEffect(() => {
    if (once.current) return;
    once.current = true;
    const answer = Object.fromEntries(q);
    // The address holds a one-time code. It does not stay in the browser history.
    window.history.replaceState(null, "", "/connect/callback");
    api("connect/finish", "POST", { answer }).then((a) => { toast(a.status === "active" ? `${a.label} is connected` : a.last_error ?? "The login did not work", a.status === "active" ? "ok" : "bad"); router.replace(`/settings?tab=connections&id=${a.id}`); }, (e) => setErr((e as Error).message));
  }, [q, router]);
  return <><Head title={err ? "Not connected" : "Connecting"} />{err ? <><Note t="bad">{err}</Note><p style={{ marginTop: 12 }}><Link className="btn main" href="/settings?tab=connections">Back to API and connections</Link></p></> : <Card><p>The login is being checked with a real call. This takes a few seconds.</p><Skeleton rows={2} /></Card>}</>;
}

function Account({ id, close }: { id: string; close: () => void }) {
  const a = useGet(`integrations/${id}`); const d = a.data; const p = `integrations/${id}`; const w = d?.can_edit && d.status !== "revoked"; const [secret, setSecret] = useState<string | null>(null);
  const hook = async (body: Row) => { const r = await api(`${p}/webhook-secret`, "POST", body); setSecret(r.secret); };
  return <Drawer title={d ? <>{d.label} <Chip s={d.status} /></> : "Connection"} onClose={close} actions={w && <>
    <Act kind="main" disabled={d.status === "disabled"} run={async () => say(await api(`${p}/test`, "POST", {}))}>Test the connection</Act>
    {d.kind === "channel" && d.status === "active" && <><Act run={() => api(`${p}/sync`, "POST", {})} done="New orders are being read">Read new orders</Act><Button onClick={() => form({ title: "Read older orders", initial: { since: today(-30) }, fields: [{ name: "since", label: "Since", type: "date", required: true }], button: "Read", submit: (v) => api(`${p}/sync`, "POST", v), done: "Older orders are being read" })}>Older orders</Button></>}
    {d.connector_code === "sftp" && d.status !== "disabled" && <Act run={() => api(`${p}/sync`, "POST", {})} done="The folder is being read">Read the folder</Act>}
    {d.one_click?.ready && <Act run={() => signIn(d.connector_code, d.connector_name, d.one_click.ask, d.id)}>Connect again</Act>}
    <Button onClick={() => form({ title: d.via_app ? "Change the name" : "Change name or keys", initial: { label: d.label }, fields: [{ name: "label", label: "Name", required: true }, ...d.fields.map((f: Row) => ({ ...toField(f), required: false, help: "Leave empty to keep the saved value" }))], submit: (v) => { const c = clean(v); return api(p, "PATCH", { label: v.label, ...(Object.keys(c).length ? { credentials: c } : {}) }); }, done: "Saved" })}>{d.via_app ? "Change the name" : "Change keys"}</Button>
    <Act run={() => api(`${p}/power`, "POST", { on: d.status === "disabled" })}>{d.status === "disabled" ? "Switch on" : "Switch off"}</Act>
    <Act kind="danger" ask="The saved keys are deleted. Orders, shipments and money records stay." run={() => api(p, "DELETE")} done="Disconnected">Disconnect</Act></>}>
    <Load of={a}>{(d) => <>{d.last_error && <Note t="bad">{d.last_error}</Note>}
      <Card><KV items={[["Provider", d.connector_name], ["Connected by", d.via_app ? "Signing in (one click)" : "Keys"], ["Type", KIND[d.kind]], ["Use", d.environment === "sandbox" ? "Test" : "Live"], ["Last worked", time(d.last_success_at)]]} /></Card>
      {(d.kind !== "service" || d.webhook_help) && <Card title="Webhook"><p className="muted">{d.webhook_help}</p><Copy value={d.webhook_url} />{secret && <><p className="muted">Secret</p><Copy value={secret} /></>}{w && <div className="actions"><Act small run={() => hook({ action: "show" })}>Show the secret</Act><Act small ask="The old secret stops working at once. Change it at the provider too." run={() => hook({ action: "new" })}>New secret</Act><Button small onClick={() => form({ title: "Secret from the provider", fields: [{ name: "secret", label: "Secret", type: "password", required: true }], submit: (v) => hook({ ...v, action: "set" }), done: "Saved" })}>Use the provider&apos;s secret</Button></div>}</Card>}
      {(d.kind === "channel" || d.connector_code === "sftp") && <Card title={d.kind === "channel" ? "Order sync" : "Files read"}>{d.syncs.length ? <table className="mini"><tbody>{d.syncs.map((s: Row) => <tr key={s.id}><td>{time(s.created_at)}</td><td>{label(s.trigger ?? s.type ?? s.mode)}</td><td>{s.records_seen ?? s.read_count ?? s.records_read ?? ""}</td><td><Chip s={s.status} /></td><td className="bad-text">{s.error}</td></tr>)}</tbody></table> : <p className="muted">No sync yet.</p>}</Card>}
      <Card title="Calls to the provider"><DataTable screen="requests" views={false} endpoint={`${p}/requests`} filters={[{ key: "failed", label: "Result", options: [["1", "Only failed"]] }]} onRow={(r) => open((c) => <Modal title={`${label(r.operation)}, ${r.response_status ?? "no answer"}`} wide onClose={c}><p><code>{r.method} {r.url}</code></p><p className="muted">Keys, phone numbers and addresses are hidden here.</p><b>Sent</b><pre>{JSON.stringify(r.request_redacted, null, 2)}</pre><b>Answer</b><pre>{JSON.stringify(r.response_redacted, null, 2)}</pre></Modal>)} columns={[{ key: "operation", label: "What", get: (r) => label(r.operation) }, { key: "response_status", label: "Answer", cell: (r) => <Chip t={r.response_status && r.response_status < 400 ? "ok" : "bad"}>{r.response_status ?? "none"}</Chip> }, { key: "duration_ms", label: "Time", num: true, get: (r) => `${r.duration_ms} ms` }, { key: "created_at", label: "When", get: (r) => time(r.created_at) }]} empty={<Empty title="No calls yet" />} /></Card>
      <Card title="Messages from the provider"><DataTable screen="inbound" views={false} endpoint={`${p}/inbound`} columns={[{ key: "topic", label: "Topic" }, { key: "signature_valid", label: "Signature", get: (r) => r.signature_valid ? "Right" : "Wrong", cell: (r) => <Chip t={r.signature_valid ? "ok" : "bad"}>{r.signature_valid ? "Right" : "Wrong"}</Chip> }, chipCol(), { key: "last_error", label: "Problem" }, { key: "created_at", label: "When", get: (r) => time(r.created_at) }]} empty={<Empty title="No messages yet" />} /></Card></>}</Load></Drawer>;
}

export function Channels() {
  const w = useMe().can("integrations:write");
  const c = useGet("sales-channels"); const wh = useGet("warehouses?limit=200");
  return <Card title="Order sources"><Load of={c}>{(d) => <div className="scroll"><table><thead><tr><th>Name</th><th>Type</th><th>Ships from</th><th /></tr></thead><tbody>{d.data.map((x: Row) => <tr key={x.id}><td>{x.name}</td><td>{label(x.type)}</td><td>{wh.data?.data.find((y: Row) => y.id === x.default_warehouse_id)?.name ?? "Chosen automatically"}</td><td>{w && <Button small onClick={() => form({ title: x.name, initial: x, fields: [{ name: "name", label: "Name", required: true }, { name: "default_warehouse_id", label: "Ship from", type: "select", placeholder: "Choose automatically", options: (wh.data?.data ?? []).map((y: Row) => [y.id, y.name]) }], submit: (v) => api(`sales-channels/${x.id}`, "PATCH", v), done: "Saved" })}>Edit</Button>}</td></tr>)}</tbody></table></div>}</Load></Card>;
}

// ---- Integration builder

const START: Record<string, Row> = {
  channel: { operations: { check: { method: "GET", path: "/orders" }, orders: { method: "GET", path: "/orders", query: { since: "{{since}}" }, list: "data" } }, mapping: { items_path: "items", order: { external_order_id: { path: "id", transform: ["string"] }, order_number: { path: "number", transform: ["string"] }, placed_at: "created_at", currency: { value: "INR" }, total_minor: { path: "total", transform: ["minor"] }, payment_method: { path: "payment", transform: [{ map: { cod: "cod", "*": "prepaid" } }] }, "shipping_address.name": "address.name", "shipping_address.phone": "address.phone", "shipping_address.line1": "address.line1", "shipping_address.city": "address.city", "shipping_address.state": "address.state", "shipping_address.postal_code": { path: "address.pincode", transform: ["string"] }, "shipping_address.country": { value: "IN" } }, item: { external_item_id: { path: "id", transform: ["string"] }, sku: "sku", name: "name", quantity: { path: "quantity", transform: ["integer"] }, unit_price_minor: { path: "price", transform: ["minor"] } } } },
  courier: { operations: { check: { method: "GET", path: "/me" }, book: { method: "POST", path: "/shipments", body: { reference: "{{reference}}", name: "{{to.name}}", phone: "{{to.phone}}", address: "{{to.line1}}", pincode: "{{to.postal_code}}", cod: "{{cod_minor|rupees}}" }, success: { path: "success", equals: true }, response: { awb: "awb", error: "message" } }, track: { method: "GET", path: "/track/{{awb}}", list: "scans", event: { status: "status", at: "time", location: "city" }, status_map: { "Picked Up": "picked_up", "In Transit": "in_transit", Delivered: "delivered" } }, cancel: { method: "POST", path: "/shipments/{{awb}}/cancel", success: { path: "success", equals: true } } } },
};
export function Builder() {
  const w = useMe().can("integrations:write"); const router = useRouter(); const show = (id: string) => router.push(`/settings?tab=connections&id=${id}`);
  return <><Note>Connect any store or courier that has an API, without writing code. You describe the calls and where each value is. A courier booking only counts when the answer holds an AWB.</Note><DataTable screen="custom" views={false} endpoint="custom-connectors" tools={w && <Button kind="main" onClick={() => form({ title: "New connector", fields: [{ name: "name", label: "Name", required: true }, { name: "kind", label: "Type", type: "select", required: true, options: [["channel", "Store: brings orders"], ["courier", "Courier: takes parcels"]] }], button: "Continue", submit: (v) => api("custom-connectors", "POST", v), done: (c) => open((close) => <Editor id={c.id} close={close} />) })}>New connector</Button>} columns={[{ key: "name", label: "Connector" }, { key: "kind", label: "Type", get: (r) => r.kind === "channel" ? "Store" : "Courier" }, { key: "latest_version", label: "Version", num: true }, { key: "accounts", label: "In use", num: true }, chipCol(), { key: "do", label: "", get: () => "", cell: (r) => w && <span className="actions"><Button small onClick={() => open((close) => <Editor id={r.id} close={close} />)}>Edit</Button>{r.latest_version && <Act small kind="main" run={() => withKeys(r, show)}>Connect</Act>}</span> }]} empty={<Empty title="No own connectors yet" />} /></>;
}
function Editor({ id, close }: { id: string; close: () => void }) { const c = useGet(`custom-connectors/${id}`); return <Modal title={c.data?.name ?? "Connector"} wide onClose={close}><Load of={c}>{(d) => <EditorForm key={d.latest_version ?? 0} d={d} close={close} />}</Load></Modal>; }
const parse = (t: string, what: string) => { try { return t.trim() ? JSON.parse(t) : undefined; } catch (e) { throw new Error(`${what} is not correct JSON: ${(e as Error).message}`); } };
function EditorForm({ d, close }: { d: Row; close: () => void }) {
  const def = d.definition ?? START[d.kind]; const [base, setBase] = useState<string>(d.base_url ?? "https://"); const [auth, setAuth] = useState<string>(d.auth_type); const [authJson, setAuthJson] = useState(def.auth ? JSON.stringify(def.auth, null, 2) : ""); const [ops, setOps] = useState(JSON.stringify(def.operations, null, 2)); const [map, setMap] = useState(def.mapping ? JSON.stringify(def.mapping, null, 2) : ""); const [sample, setSample] = useState(""); const [step, setStep] = useState(d.kind === "courier" ? "book" : "orders"); const [r, setR] = useState<Row | null>(null); const [err, setErr] = useState("");
  const body = () => ({ base_url: base.trim(), auth_type: auth, ...(authJson.trim() ? { auth: parse(authJson, "The login setting") } : {}), operations: parse(ops, "The calls"), ...(d.kind === "channel" ? { mapping: parse(map, "The order fields") } : {}) });
  const run = async (f: () => Promise<void>) => { setErr(""); try { await f(); } catch (e) { setErr((e as Error).message); } };
  return <div className="rows">{err && <Note t="bad">{err}</Note>}
    <div className="fields"><label className="field half">Base address<input value={base} onChange={(e) => setBase(e.target.value)} /></label><label className="field half">Login<select value={auth} onChange={(e) => setAuth(e.target.value)}><option value="none">None</option><option value="api_key">API key in a header</option><option value="bearer">Bearer token</option><option value="basic">User name and password</option><option value="oauth2">OAuth 2 client credentials</option></select></label></div>
    {["api_key", "oauth2"].includes(auth) && <label className="field">Login setting (JSON)<textarea className="mono" rows={3} placeholder={auth === "api_key" ? '{"name": "X-Api-Key"}' : '{"token_url": "https://api.example.com/oauth/token"}'} value={authJson} onChange={(e) => setAuthJson(e.target.value)} /></label>}
    <label className="field">Calls (JSON)<textarea className="mono" rows={14} spellCheck={false} value={ops} onChange={(e) => setOps(e.target.value)} /><small className="muted">{d.kind === "courier" ? "Steps: check, rates, book, book_return, label, cancel, track, ndr_reattempt and more. Steps you leave out are shown as not available." : "Steps: check, orders, order, fulfil. fulfil sends the AWB back to the store."}</small></label>
    {d.kind === "channel" && <label className="field">Where each order field is (JSON)<textarea className="mono" rows={14} spellCheck={false} value={map} onChange={(e) => setMap(e.target.value)} /></label>}
    <Card title="Try it with a sample answer"><div className="rows">{d.kind === "courier" && <select aria-label="Step" value={step} onChange={(e) => setStep(e.target.value)}>{["book", "track", "cancel", "rates", "label"].map((s) => <option key={s} value={s}>{label(s)}</option>)}</select>}<textarea aria-label="Sample answer" className="mono" rows={6} placeholder="Paste a JSON answer of the API here. Nothing is sent and nothing is saved." value={sample} onChange={(e) => setSample(e.target.value)} /><div><Button onClick={() => run(async () => setR(await api(`custom-connectors/${d.id}/test`, "POST", { definition: body(), step, ...(sample.trim() ? { sample: parse(sample, "The sample") } : {}) }, true)))}>Try</Button></div>{r && <><Checks list={r.checks} />{r.result && <pre>{JSON.stringify(r.result, null, 2)}</pre>}</>}</div></Card>
    <div className="form-foot">{d.accounts > 0 && <Button onClick={() => run(async () => { await api(`custom-connectors/${d.id}/versions`, "POST", { ...body(), apply: true }); toast("The new version is in use"); close(); })}>Save and use it now</Button>}<Button kind="main" onClick={() => run(async () => { await api(`custom-connectors/${d.id}/versions`, "POST", body()); toast("The version is saved"); close(); })}>Save version</Button></div></div>;
}
