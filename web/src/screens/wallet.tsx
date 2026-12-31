"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useEffect, useState } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { money, time } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Act, Button, Card, Chip, Copy, Drawer, Empty, Form, Head, Load, Note, Tabs, form, open, toast, type Field } from "@/ui/kit";
import { DataTable, chipCol, opts, type Column } from "@/ui/table";
import { Logo } from "@/ui/logo";

const TYPES: Record<string, string> = { recharge: "Recharge", shipment: "Shipment", shipment_refund: "Cancelled shipment", rto: "Return to origin (RTO)", extra_weight: "Extra weight", correction: "Correction", payout: "Paid back to you" };
const entryColumns: Column[] = [
  { key: "created_at", label: "When", get: (r) => time(r.created_at) },
  { key: "type", label: "Entry", get: (r) => TYPES[r.type], cell: (r) => <>{TYPES[r.type]}<small>{r.memo}{r.bank_reference && `, ${r.bank_reference}`}</small></> },
  { key: "awb_number", label: "Shipment", get: (r) => r.awb_number ?? r.shipment_number ?? "", cell: (r) => r.shipment_id ? <Link className="mono" href={`/shipments?id=${r.shipment_id}`}>{r.awb_number ?? r.shipment_number}</Link> : "" },
  { key: "in", label: "Money in", num: true, get: (r) => r.amount_minor > 0 ? r.amount_minor / 100 : "", cell: (r) => r.amount_minor > 0 ? <span style={{ color: "var(--ok)" }}>{money(r.amount_minor)}</span> : "" },
  { key: "out", label: "Money out", num: true, get: (r) => r.amount_minor < 0 ? -r.amount_minor / 100 : "", cell: (r) => r.amount_minor < 0 ? money(-r.amount_minor) : "" },
  { key: "balance_after_minor", label: "Balance", num: true, get: (r) => r.balance_after_minor / 100, cell: (r) => <b className={r.balance_after_minor < 0 ? "bad-text" : ""}>{money(r.balance_after_minor)}</b> },
];
const entryFilters = [{ key: "type", label: "Entry", options: Object.entries(TYPES) as [string, string][] }, { key: "created_from", label: "From", type: "date" as const }, { key: "created_to", label: "To", type: "date" as const }];

// ---- The wallet of a company

export function Wallet() {
  const me = useMe(); const d = useGet("wallet", 30000); const w = me.can("finance:write");
  const recharge = (x: Row) => form({ title: "Recharge the wallet", intro: "You pay on Razorpay's own window. The money counts as soon as Razorpay confirms it.", initial: { amount_minor: null }, fields: [{ name: "amount_minor", label: "Amount", type: "money", required: true, min: x.min_recharge_minor / 100, help: `At least ${money(x.min_recharge_minor)}` }], button: "Continue to payment", submit: (v) => api("wallet/recharges", "POST", v), done: (r: Row) => location.assign(`/pay/${r.id}`) });
  const warn = (x: Row) => form({ title: "Low balance message", initial: x.wallet, fields: [{ name: "low_balance_minor", label: "Tell us when the balance falls below", type: "money", help: "Owners, admins and finance get a message once. Leave empty to switch it off." }], submit: (v) => api("wallet", "PATCH", v), done: "Saved" });
  return <><Head title="Wallet" sub="Recharge first, then ship. Every rupee in and out is listed here.">{d.data?.wallet && w && <><Button onClick={() => warn(d.data)}>Low balance message</Button>{d.data.online && <Button kind="main" onClick={() => recharge(d.data)}>Recharge</Button>}</>}</Head>
    <Load of={d}>{(x) => !x.wallet ? <Empty title="The wallet is not switched on"><p>Shipments are booked without a recharge for now.</p></Empty> : <>
      {x.wallet.mode === "exempt" && <Note>This company does not have to recharge. Shipping costs are only noted here, so the balance may go below zero.</Note>}
      {!x.online && <Note t="warn">Online recharge is not connected yet. Pay by bank transfer to Auxoraship; the amount appears here once it is confirmed.</Note>}
      {x.online && x.test_mode && <Note t="warn">Razorpay is in test mode. No real money moves.</Note>}
      {x.wallet.mode === "prepaid" && x.wallet.available_minor <= 0 && <Note t="bad">The wallet is empty. New shipments cannot be booked until you recharge.</Note>}
      <div className="stats">
        <div><span>You can spend</span><strong className={x.wallet.available_minor < 0 ? "bad-text" : ""}>{money(x.wallet.available_minor)}</strong><small>Balance without the money kept aside</small></div>
        <div><span>Balance</span><strong>{money(x.wallet.balance_minor)}</strong><small>All entries added up</small></div>
        <div><span>Kept aside</span><strong>{money(x.wallet.held_minor)}</strong><small>Waiting for a courier&apos;s answer</small></div>
      </div>
      <Tabs tabs={[{ id: "entries", label: "Statement", body: () => <DataTable screen="wallet" endpoint="wallet/entries" search="AWB or reference" filters={entryFilters} columns={entryColumns} empty={<Empty title="No entries yet"><p>Recharges and shipping costs appear here.</p></Empty>} /> },
        { id: "payments", label: "Online payments", body: () => <Payments w={w} /> }, { id: "rules", label: "How you are charged", body: () => <Rules r={x.rules} /> }]} /></>}</Load></>;
}
function Payments({ w }: { w: boolean }) {
  return <DataTable screen="recharges" endpoint="wallet/recharges" filters={[{ key: "status", label: "Status", options: opts("created paid failed") }]} columns={[{ key: "number", label: "Payment" }, { key: "amount_minor", label: "Amount", num: true, get: (r) => r.amount_minor / 100, cell: (r) => money(r.amount_minor) },
    { ...chipCol(), cell: (r) => r.status === "created" ? <Chip t="warn">Not paid yet</Chip> : <><Chip s={r.status} />{r.error && <small>{r.error}</small>}</> }, { key: "provider_payment_id", label: "Razorpay number", cell: (r) => <span className="mono">{r.provider_payment_id ?? ""}</span> }, { key: "created_at", label: "Started", get: (r) => time(r.created_at) }, { key: "paid_at", label: "Paid", get: (r) => time(r.paid_at) },
    { key: "do", label: "", get: () => "", cell: (r) => w && r.status === "created" && <span className="actions"><Button small kind="main" onClick={() => location.assign(`/pay/${r.id}`)}>Pay now</Button><Act small run={async () => { const x = await api(`wallet/recharges/${r.id}/confirm`, "POST", {}); toast(x.status === "paid" ? "The money has arrived" : "Razorpay has no payment for this yet", x.status === "paid" ? "ok" : "warn"); }}>Check again</Act></span> }]}
    empty={<Empty title="No online payments yet" />} />;
}
function Rules({ r }: { r: Row }) {
  return <Card title="How you are charged"><ul>
    <li>Before a booking, the price is kept aside. It is charged only when the courier confirms with an AWB number.</li>
    <li>If the courier refuses, nothing is charged. If the answer is unclear, the money stays aside until it is clear.</li>
    <li>{r.cancel === "refund" ? "If the courier confirms a cancellation, the full price comes back to the wallet." : "A cancelled shipment is not paid back."}</li>
    {r.basis !== "fee_only" && r.rto !== "none" && <li>A parcel that comes back (RTO) is charged when it turns around. This can take the wallet below zero; new bookings then wait for a recharge.</li>}
    <li>Entries are never changed or deleted. A mistake is put right with a second entry.</li></ul></Card>;
}

// ---- Payment page. It is outside the panel, because only here the window of Razorpay may load.

type Checkout = { open: () => void; on: (event: string, f: (r: Row) => void) => void };
declare global { interface Window { Razorpay?: new (o: Row) => Checkout } }

export function Pay() {
  const { id } = useParams<{ id: string }>();
  const r = useGet(`wallet/recharges/${id}`); const me = useGet("me");
  const [ready, setReady] = useState(false); const [err, setErr] = useState(""); const [busy, setBusy] = useState(false);
  useEffect(() => {
    document.title = "Payment · Auxoraship";
    const s = document.createElement("script");
    s.src = "https://checkout.razorpay.com/v1/checkout.js";
    s.onload = () => setReady(true);
    s.onerror = () => setErr("The payment window did not load. Check your connection or ad blocker, then reload this page.");
    document.head.append(s);
    return () => s.remove();
  }, []);
  const confirm = async (v: Row) => {
    setBusy(true); setErr("");
    try {
      for (let i = 0; i < 6; i++) {
        if ((await api(`wallet/recharges/${id}/confirm`, "POST", v)).status === "paid") return;
        await new Promise((ok) => setTimeout(ok, 2500));
      }
      setErr("Razorpay has not confirmed the money yet. You do not have to pay again: the wallet is updated by itself when it arrives.");
    } catch (e) { setErr((e as Error).message); } finally { setBusy(false); }
  };
  const pay = (x: Row) => {
    setErr("");
    const c = new window.Razorpay!({ key: x.key_id, order_id: x.provider_order_id, amount: x.amount_minor, currency: "INR", name: "Auxoraship", description: `Wallet recharge ${x.number}`, prefill: { name: me.data?.user.full_name, email: me.data?.user.email }, theme: { color: getComputedStyle(document.documentElement).getPropertyValue("--accent").trim() },
      handler: (a: Row) => confirm({ razorpay_payment_id: a.razorpay_payment_id, razorpay_signature: a.razorpay_signature }) });
    c.on("payment.failed", (a) => setErr(a.error?.description ?? "The payment failed. Nothing was added to the wallet."));
    c.open();
  };
  return <div><Logo /><div className="card"><Load of={r}>{(x) => x.status === "paid" ? <><h1>Payment received</h1><p className="sub">{money(x.amount_minor)} is in your wallet.</p><Link className="btn main" href="/wallet">Back to the wallet</Link></> : <>
    <h1>{money(x.amount_minor)}</h1><p className="sub">Wallet recharge {x.number} for {me.data?.company.name ?? "your company"}</p>
    {x.test_mode && <Note t="warn">Test mode: no real money moves.</Note>}
    {err && <Note t="bad">{err}</Note>}
    {x.status === "failed" || !x.key_id ? <Note t="bad">{x.error ?? "Online payment is not connected."}</Note> : <Button kind="main" busy={busy || (!ready && !err)} disabled={!ready} onClick={() => pay(x)}>{busy ? "Waiting for Razorpay" : "Pay with Razorpay"}</Button>}
    <p className="under"><Link href="/wallet">Back to the wallet</Link></p></>}</Load></div></div>;
}

// ---- For the super admin

const BASE = "/panel/platform/wallets";
export function PlatformWallets() {
  const d = useGet(BASE);
  const saved = () => { toast("Saved"); d.reload(); };
  return <Load of={d}>{(x) => <>
    {!x.rules.enabled && <Note t="warn">The wallet is off. Companies ship without recharging. {x.missing.length > 0 && <>Still to decide: {x.missing.join(", ")}.</>}</Note>}
    <Card title="Companies"><div className="scroll"><table><thead><tr><th>Company</th><th>Pays</th><th className="num">Balance</th><th className="num">Kept aside</th><th className="num">Recharged</th><th className="num">Spent</th><th /></tr></thead><tbody>
      {x.companies.map((c: Row) => <tr key={c.tenant_id}><td><b>{c.name}</b></td><td>{c.mode === "exempt" ? <Chip t="info">No recharge needed</Chip> : <Chip t="mute">Prepaid</Chip>}</td><td className="num"><b className={c.balance_minor < 0 ? "bad-text" : ""}>{money(c.balance_minor)}</b></td><td className="num">{money(c.held_minor)}</td><td className="num">{money(c.recharged_minor)}</td><td className="num">{money(c.spent_minor)}</td>
        <td><span className="actions"><Button small onClick={() => entry(c, d.reload)}>Add entry</Button><Button small onClick={() => open((close) => <Drawer title={c.name} onClose={close}><DataTable screen="platform-wallet" views={false} endpoint={`${BASE}/${c.tenant_id}/entries`} columns={entryColumns.map((k) => k.key === "awb_number" ? { ...k, cell: undefined } : k)} empty={<Empty title="No entries yet" />} /></Drawer>)}>Statement</Button><Button small onClick={() => form({ title: c.name, initial: c, fields: [{ name: "mode", label: "How this company pays", type: "select", required: true, options: [["prepaid", "Recharges first, no booking without balance"], ["exempt", "No recharge needed, balance may go below zero"]] }], submit: (v) => api(`${BASE}/${c.tenant_id}/mode`, "POST", v), done: saved })}>Change</Button></span></td></tr>)}
    </tbody></table></div></Card>
    <Card title="Rules" actions={<Chip t={x.rules.enabled ? "ok" : "mute"}>{x.rules.enabled ? "On" : "Off"}</Chip>}><Form key={JSON.stringify(x.rules)} keep initial={x.rules} fields={ruleFields} submit={(v) => api(`${BASE}/rules`, "PUT", v)} onDone={saved} /></Card>
    <Card title="Razorpay" actions={<Chip t={x.razorpay.connected ? (x.razorpay.test_mode ? "warn" : "ok") : "mute"}>{x.razorpay.connected ? (x.razorpay.test_mode ? "Test mode" : "Connected") : "Not connected"}</Chip>}>
      <ol><li>In the Razorpay Dashboard, make an API key and paste both parts here.</li><li>Turn on automatic capture of payments there. Only captured money counts.</li><li>Add a webhook with this address, a secret of your own and the events order.paid and payment.captured.</li></ol>
      <Copy value={x.razorpay.webhook_url} />
      <Form key={x.razorpay.key_id ?? "new"} keep initial={{ key_id: x.razorpay.key_id }} fields={[{ name: "key_id", label: "Key ID", required: true, half: true, placeholder: "rzp_live_…" }, { name: "key_secret", label: "Key secret", type: "password", half: true, required: !x.razorpay.connected, help: x.razorpay.connected ? "Leave empty to keep the saved one" : undefined }, { name: "webhook_secret", label: "Webhook secret", type: "password", half: true, help: x.razorpay.webhook_set ? "Leave empty to keep the saved one" : "Without it, a payment is found a few minutes later" }]} button="Test and save" submit={(v) => api(`${BASE}/razorpay`, "PUT", v)} onDone={saved} />
      {x.razorpay.connected && <Act kind="danger" small ask="Companies can no longer recharge online. Money already in the wallets stays." run={async () => { await api(`${BASE}/razorpay`, "DELETE"); d.reload(); }} done="Removed">Disconnect Razorpay</Act>}</Card></>}</Load>;
}

const own = (v: Row) => v.basis !== "fee_only";
const ruleFields: Field[] = [
  { name: "basis", label: "What a shipment costs", type: "select", placeholder: "Not decided", options: [["courier_rate", "The courier's price, plus your margin"], ["fee_only", "Only a fixed fee; the company pays its courier itself"]] },
  { name: "margin_bp", label: "Your margin", type: "percent", half: true, show: own, help: "Of the courier's price with GST. Write 0 for none." },
  { name: "margin_fixed_minor", label: "Your amount for each shipment", type: "money", half: true, help: "Without GST. Write 0 for none." },
  { name: "gst_bp", label: "GST on your own part", type: "percent", half: true, help: "Ask your accountant for the rate" },
  { name: "min_recharge_minor", label: "Smallest recharge", type: "money", half: true },
  { name: "rto", label: "When a parcel comes back (RTO)", type: "select", half: true, show: own, placeholder: "Not decided", options: [["courier", "Charge the courier's RTO price"], ["courier_plus", "Charge the RTO price plus your margin"], ["none", "Charge nothing"]] },
  { name: "cancel", label: "When a shipment is cancelled", type: "select", half: true, placeholder: "Not decided", options: [["refund", "Give the full price back"], ["keep", "Give nothing back"]] },
  { name: "enabled", label: "Switch the wallet on for all companies", type: "check", help: "From then on every new booking is charged by these rules" },
];

const KINDS: [string, string][] = [["bank_recharge", "Recharge by bank transfer"], ["extra_weight", "Charge extra weight"], ["rto", "Charge an RTO"], ["add", "Correction: add money"], ["take", "Correction: take money"], ["payout", "Paid back to the company"]];
const entry = (c: Row, reload: () => void) => form({ title: `Add an entry for ${c.name}`, intro: "The company sees this entry. It cannot be edited or deleted; a mistake needs an opposite entry.", initial: { kind: "bank_recharge" }, fields: [
  { name: "kind", label: "What is it", type: "select", required: true, options: KINDS },
  { name: "amount_minor", label: "Amount", type: "money", required: true, half: true, min: 0 },
  { name: "reference", label: "Reference", required: true, half: true, help: "For a bank transfer, the UTR. Each one counts once." },
  { name: "awb_number", label: "AWB or shipment number", show: (v) => ["extra_weight", "rto", "add", "take"].includes(v.kind) },
  { name: "note", label: "Reason", show: (v) => v.kind !== "bank_recharge" }], button: "Add entry", submit: (v) => api(`${BASE}/${c.tenant_id}/entries`, "POST", v), done: () => { toast("The entry is saved"); reload(); } });
