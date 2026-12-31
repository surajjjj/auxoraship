"use client";

import Link from "next/link";
import { useEffect } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { countries, country, kg, label, money, pct, time } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Act, Button, Card, Chip, Drawer, Empty, Head, KV, Load, Note, Pay, Person, TestTag, form, toast, useUrl, watchJob, type Field } from "@/ui/kit";
import { DataTable, opts } from "@/ui/table";
import { shipOrder } from "@/ui/booking";
import { AutoAssign, Pack, assign, canPack, cancelShipments, editPack, editPacks, many, notNow, packText, printLabels } from "@/ui/assign";
import { importFile } from "./imports";

const STATES = "Andaman and Nicobar Islands,Andhra Pradesh,Arunachal Pradesh,Assam,Bihar,Chandigarh,Chhattisgarh,Dadra and Nagar Haveli and Daman and Diu,Delhi,Goa,Gujarat,Haryana,Himachal Pradesh,Jammu and Kashmir,Jharkhand,Karnataka,Kerala,Ladakh,Lakshadweep,Madhya Pradesh,Maharashtra,Manipur,Meghalaya,Mizoram,Nagaland,Odisha,Puducherry,Punjab,Rajasthan,Sikkim,Tamil Nadu,Telangana,Tripura,Uttar Pradesh,Uttarakhand,West Bengal".split(",");
export const stateOptions = STATES.map((s) => [s, s] as [string, string]);
export const addressFields = (p: string): Field[] => [
  { name: `${p}name`, label: "Name", required: true, half: true }, { name: `${p}phone`, label: "Phone", half: true }, { name: `${p}line1`, label: "House, street and area", required: true }, { name: `${p}line2`, label: "Address line 2", half: true }, { name: `${p}landmark`, label: "Landmark", half: true },
  { name: `${p}postal_code`, label: "Pincode or postal code", required: true, half: true }, { name: `${p}city`, label: "City", half: true }, { name: `${p}state`, label: "State", type: "select", options: stateOptions, half: true, show: (v) => (v[`${p}country`] ?? "IN") === "IN" }, { name: `${p}state`, label: "State or region", half: true, show: (v) => (v[`${p}country`] ?? "IN") !== "IN" },
  { name: `${p}country`, label: "Country", type: "select", options: countries, required: true, half: true },
];

const far = (v: Row) => (v["shipping_address.country"] ?? "IN") !== "IN";
const ABROAD: Field[] = [{ name: "customs.purpose", label: "Reason for export", type: "select", placeholder: "Sale", options: opts("sale gift sample return repair"), half: true, show: far }, { name: "customs.terms", label: "Who pays import duty", type: "select", placeholder: "As in Settings", options: [["DAP", "The buyer (DAP)"], ["DDP", "We pay (DDP)"]], half: true, show: far }, { name: "customs.description", label: "What is inside, for customs", show: far }];

type Item = { sku: string; name: string; quantity: number; price: string };
const Items = ({ value, set, skus }: { value: Item[]; set: (v: Item[]) => void; skus: Row[] }) => <div className="rows">
  <datalist id="skus">{skus.map((s) => <option key={s.id} value={s.code}>{s.product}</option>)}</datalist>
  {value.map((i, n) => { const ch = (x: Partial<Item>) => set(value.map((y, k) => (k === n ? { ...y, ...x } : y))); return <div key={n} className="rowline" style={{ gridTemplateColumns: "1fr 1.6fr 70px 100px auto" }}>
    <input aria-label="SKU" placeholder="SKU" list="skus" value={i.sku} onChange={(e) => { const s = skus.find((k) => k.code === e.target.value); ch({ sku: e.target.value, ...(s && !i.name ? { name: s.product } : {}) }); }} />
    <input aria-label="Product name" placeholder="Product name" value={i.name} onChange={(e) => ch({ name: e.target.value })} /><input aria-label="Pieces" type="number" min={1} value={i.quantity} onChange={(e) => ch({ quantity: Number(e.target.value) })} /><input aria-label="Price for one" type="number" step="any" placeholder="₹ each" value={i.price} onChange={(e) => ch({ price: e.target.value })} />
    {value.length > 1 ? <Button small aria-label="Remove" onClick={() => set(value.filter((_, k) => k !== n))}>×</Button> : <span />}</div>; })}
  <div><Button small onClick={() => set([...value, { sku: "", name: "", quantity: 1, price: "" }])}>Add a product</Button></div>
</div>;

async function newOrder(done: (id: string) => void) {
  const p = await api("products?limit=200").catch(() => ({ data: [] }));
  const skus = p.data.flatMap((x: Row) => x.skus.map((s: Row) => ({ ...s, product: x.name })));
  form({
    title: "New order", wide: true, button: "Save order", initial: { payment_method: "prepaid", shipping_address: { country: "IN" }, items: [{ sku: "", name: "", quantity: 1, price: "" }] },
    fields: [{ name: "order_number", label: "Order number", required: true, half: true }, { name: "payment_method", label: "Payment", type: "select", options: opts("prepaid cod partial_cod"), required: true, half: true }, { name: "t1", type: "title", label: "Deliver to" }, ...addressFields("shipping_address."), { name: "t2", type: "title", label: "Products" },
      { name: "items", type: "custom", render: (v, set) => <Items value={v} set={set} skus={skus} /> }, { name: "shipping_minor", label: "Shipping charged to the buyer", type: "money", half: true }, { name: "discount_minor", label: "Discount", type: "money", half: true }, { name: "cod_amount_minor", label: "Cash to collect", type: "money", half: true, required: true, show: (v) => v.payment_method === "partial_cod" }, { name: "buyer_gstin", label: "GSTIN of the buyer", half: true, help: "Only when a business buys" }, { name: "notes", label: "Note", type: "area" }],
    submit: async (v) => {
      const items = (v.items as Item[]).filter((i) => i.name.trim() || i.sku.trim());
      if (!items.length || items.some((i) => !i.name.trim() || !(i.quantity > 0) || i.price === "")) throw new Error("Give each product a name, pieces and a price.");
      const lines = items.map((i, n) => ({ external_item_id: String(n + 1), sku: i.sku.trim() || null, name: i.name.trim(), quantity: i.quantity, unit_price_minor: Math.round(Number(i.price) * 100) }));
      const sub = lines.reduce((a, i) => a + i.quantity * i.unit_price_minor, 0);
      return api("orders", "POST", { ...v, items: lines, external_order_id: v.order_number, placed_at: new Date().toISOString(), currency: "INR", subtotal_minor: sub, total_minor: Math.max(0, sub + (v.shipping_minor ?? 0) - (v.discount_minor ?? 0)), shipping_address: v.shipping_address });
    }, done: (o) => { toast(`Order ${o.order_number} is saved`); done(o.id); },
  });
}

export function Orders() {
  const url = useUrl(); const me = useMe();
  const counts = useGet<Record<string, number>>("orders/counts", 60000);
  const ch = useGet("sales-channels"); const wh = useGet(me.can("inventory:read") ? "warehouses?limit=200" : null);
  const warehouses = (wh.data?.data ?? []).map((w: Row) => [w.id, w.name] as [string, string]);
  const write = me.can("orders:write");
  const bulk = (action: string, name: string) => async (ids: string[], rows: Row[]) => {
    const send = async (value?: string) => { if (ids.length > 200) throw new Error("Choose at most 200 orders."); const r = await api("orders/bulk", "POST", { ids, action, value }); many(name, r, ids.length); };
    if (action === "release") return send().catch((e) => toast(e.message, "bad"));
    const field: Field = action === "warehouse" ? { name: "value", label: "Warehouse", type: "select", options: warehouses, required: true } : { name: "value", label: action === "tag" ? "Tag" : "Reason", required: true };
    form({ title: `${name}: ${rows.length} orders`, fields: [field], button: name, submit: (v) => send(v.value) });
  };
  const c = counts.data ?? {};
  const add = url.get("new") === "1";
  useEffect(() => { if (!add) return; url.set({ new: null }, true); if (write) newOrder((id) => url.set({ id })); }, [add]); // eslint-disable-line react-hooks/exhaustive-deps
  return <>
    <Head title="Orders" sub="Orders from every store in one list.">{me.can("automation:write") && me.can("shipments:write") && <AutoAssign />}{write && <><Button onClick={() => importFile("orders")}>Import a file</Button><Button kind="main" onClick={() => newOrder((id) => url.set({ id }))}>New order</Button></>}</Head>
    <DataTable screen="orders" endpoint="orders" search="Order number, name or phone" sort="-placed_at" onRow={(r) => url.set({ id: r.id })}
      status={{ key: "status", items: [{ value: "", label: "All" }, ...["ready", "new", "on_hold", "processing", "completed", "cancelled"].map((s) => ({ value: s, label: s === "new" ? "To correct" : label(s), count: c[s] ?? 0 }))] }}
      filters={[{ key: "payment_method", label: "Payment", options: opts("cod prepaid partial_cod") }, { key: "sales_channel_id", label: "Store", options: (ch.data?.data ?? []).map((x: Row) => [x.id, x.name]) }, { key: "warehouse_id", label: "Warehouse", options: warehouses }, { key: "risk", label: "RTO risk", options: opts("high medium low") }, { key: "tag", label: "Tag", type: "text" }, { key: "placed_from", label: "From", type: "date" }, { key: "placed_to", label: "To", type: "date" }]}
      columns={[
        { key: "order_number", label: "Order" }, { key: "placed_at", label: "Placed", get: (r) => time(r.placed_at), sort: "placed_at" }, { key: "status", label: "Status", get: (r) => label(r.status), cell: (r) => <Chip s={r.status}>{r.status === "new" ? "To correct" : undefined}</Chip> },
        { key: "buyer", label: "Buyer", get: (r) => r.shipping_address?.name, cell: (r) => <Person name={r.shipping_address?.name}>{r.shipping_address?.city} {r.shipping_address?.postal_code} {["invalid", "warning"].includes(r.address_quality) && <Chip s={r.address_quality}>Check address</Chip>}</Person> },
        { key: "phone", label: "Phone", get: (r) => r.shipping_address?.phone, off: true }, { key: "pincode", label: "Pincode", get: (r) => r.shipping_address?.postal_code, off: true },
        { key: "items", label: "Products", get: (r) => r.items.map((i: Row) => `${i.quantity} × ${i.name}`).join(", ") }, { key: "total_minor", label: "Total", num: true, get: (r) => r.total_minor / 100, cell: (r) => money(r.total_minor, r.currency), sort: "total" },
        { key: "payment_method", label: "Payment", get: (r) => label(r.payment_method), cell: (r) => <Pay m={r.payment_method} /> }, { key: "cod", label: "To collect", num: true, get: (r) => r.cod_amount_minor / 100, cell: (r) => (r.cod_amount_minor ? money(r.cod_amount_minor) : "–"), off: true },
        { key: "channel_name", label: "Store" }, { key: "tags", label: "Tags", get: (r) => r.tags.join(", "), off: true }, { key: "box", label: "Weight and box", get: (r) => packText(r.box), cell: (r) => write && canPack(r) && r.box ? <button className="cell-edit" title="Change weight and box" onClick={() => editPack(r)}><Pack b={r.box} /></button> : <Pack b={r.box} /> },
        { key: "shipment", label: "Courier", get: (r) => [r.shipment?.courier_name, r.shipment?.awb_numbers.join(" ")].filter(Boolean).join(" "), cell: (r) => r.shipment ? <><Link href={`/shipments?id=${r.shipment.id}`}>{r.shipment.courier_name ?? r.shipment.number}</Link>{r.shipment.awb_numbers.length > 0 && <small className="mono">{r.shipment.awb_numbers.join(", ")}</small>}<small>{label(r.shipment.status)}</small></> : r.store_shipment && r.status !== "cancelled" ? <>{r.store_shipment.awb || "By the store"}<small>{STORE_STATE[r.store_shipment.state]}</small></> : "–" },
        { key: "ship", label: "", get: () => "", cell: (r) => me.can("shipments:write") && !notNow(r) ? <Button small kind={r.store_shipment ? "plain" : "main"} onClick={() => shipOrder(r)}>Assign</Button> : r.shipment?.awb_numbers.length > 0 && r.shipment.status !== "cancelled" ? <Button small onClick={() => printLabels([r.id])}>Label</Button> : null },
      ]}
      bulk={[...(me.can("shipments:write") ? [{ label: "Assign courier", run: (_: string[], rows: Row[]) => assign(rows) }] : []), { label: "Download labels", run: printLabels }, ...(write ? [{ label: "Set weight and box", run: (_: string[], rows: Row[]) => editPacks(rows) }, { label: "Hold", run: bulk("hold", "Hold") }, { label: "Release", run: bulk("release", "Release") }, { label: "Add tag", run: bulk("tag", "Add tag") }, { label: "Set warehouse", run: bulk("warehouse", "Set warehouse") }, ...(me.can("shipments:write") ? [{ label: "Cancel courier", danger: true, run: cancelShipments }] : []), { label: "Cancel orders", danger: true, run: bulk("cancel", "Cancel orders") }] : [])]}
      empty={<Empty title="No orders yet"><p>Connect a store and the orders come in by themselves. You can also import a file or add one by hand.</p>{me.can("integrations:read") && <Link className="btn main" href="/settings?tab=connections">Connect a store</Link>}</Empty>} />
    {url.get("id") && <Order key={url.get("id")} id={url.get("id")} close={() => url.set({ id: null })} />}
  </>;
}

const what = (h: Row) => h.event_type === "status_changed" || h.to_status ? `${label(h.event_type)}${h.to_status ? `: ${label(h.to_status)}` : ""}` : label(h.event_type);

const ANSWER: Record<string, [string, "ok" | "warn" | "bad" | "mute"]> = { waiting: ["Waiting for the buyer", "warn"], confirmed: ["Confirmed", "ok"], declined: ["The buyer said no", "bad"], no_answer: ["No answer", "bad"], closed: ["Not needed any more", "mute"] };
const STORE_STATE: Record<string, string> = { waiting: "Not sent yet", shipped: "On the way", out: "Out for delivery", delivered: "Delivered", returning: "Coming back", returned: "Returned" };
function StoreShipment({ s }: { s: Row }) {
  return <Card title="Shipped by your store" actions={<Chip t={{ delivered: "ok", returning: "bad", returned: "bad" }[s.state as string] ?? "warn"}>{STORE_STATE[s.state]}</Chip>}>
    <KV items={[["Through", s.by || undefined], ["Courier", s.courier || undefined], ["AWB", s.awb || undefined], ["Last news", s.note || undefined]]} />
    <p className="muted">Your store books the courier for this order, so it cannot be booked here a second time. Change or cancel it in the store.{s.url && <> <a href={s.url} target="_blank" rel="noopener noreferrer">Tracking page</a></>}</p>
  </Card>;
}

function CodAnswer({ d, write }: { d: Row; write: boolean }) {
  const c = d.cod_confirmation; const act = (action: string) => () => api(`orders/${d.id}/cod-confirmation`, "POST", { action });
  const failed = c.messages.find((m: Row) => m.status !== "queued" && m.error);
  return <Card title="Does the buyer want it?" actions={<Chip t={ANSWER[c.status][1]}>{ANSWER[c.status][0]}</Chip>}>
    <p>{c.answered_at ? `${c.answered_by === "buyer" ? "The buyer answered" : "Your team wrote down the answer"} on ${time(c.answered_at)}.` : c.url ? <>Cash on delivery {money(c.amount_minor, d.currency)}. {c.sent_count ? `Asked ${c.sent_count === 1 ? "once" : `${c.sent_count} times`}, last on ${time(c.last_sent_at)}.` : "The question has not been sent yet."} {c.status === "waiting" && `Waits until ${time(c.expires_at)}.`}</> : "Someone released or cancelled the order without an answer."}</p>
    {c.url && !c.sent_count && failed && <Note t="warn">{failed.error} Copy the link and send it yourself, or call the buyer.</Note>}
    {c.url && write && <div className="actions" style={{ marginTop: 10 }}><Button small onClick={async () => { await navigator.clipboard.writeText(c.url); toast("The link is copied"); }}>Copy the link</Button>{c.status === "waiting" && <Act small run={act("send")} done="The question is sent">Send again</Act>}<Act small run={act("yes")} done="The order is confirmed">Buyer said yes on the phone</Act><Act small kind="danger" ask="This cancels the order." run={act("no")} done="The order is cancelled">Buyer said no</Act></div>}
  </Card>;
}

function Order({ id, close }: { id: string; close: () => void }) {
  const o = useGet(`orders/${id}`); const me = useMe(); const d = o.data;
  const write = me.can("orders:write");
  const open_ = d && !d.store_shipment && !["completed", "cancelled"].includes(d.status);
  const reason = (title: string, path: string, danger?: string) => form({ title, intro: danger, fields: [{ name: "reason", label: "Reason", required: true }], button: title, submit: (v) => api(`orders/${id}/${path}`, "POST", v), done: "Saved" });
  return <Drawer title={d ? <>Order {d.order_number} <Chip s={d.status}>{d.status === "new" ? "To correct" : undefined}</Chip></> : "Order"} onClose={close} actions={d && <>
    {me.can("shipments:write") && !notNow(d) && <Button kind={d.store_shipment ? "plain" : "main"} onClick={() => shipOrder(d)}>Assign courier</Button>}
    {write && open_ && <Button onClick={() => form({ title: "Edit order", wide: true, initial: d, fields: [...addressFields("shipping_address."), { name: "cod_amount_minor", label: "Cash to collect", type: "money", half: true, show: () => d.payment_method !== "prepaid" }, { name: "buyer_gstin", label: "GSTIN of the buyer", half: true, help: "Only when a business buys" }, ...ABROAD, { name: "tags", label: "Tags", type: "list", help: "One on each line" }, { name: "notes", label: "Note", type: "area" }], submit: (v) => { if (d.payment_method === "prepaid") delete v.cod_amount_minor; return api(`orders/${id}`, "PATCH", v); }, done: "The order is saved" })}>Edit</Button>}
    {write && open_ && (d.status === "on_hold" ? <Act run={() => api(`orders/${id}/release`, "POST", {})} done="The order is released">Release</Act> : <Button onClick={() => reason("Hold the order", "hold")}>Hold</Button>)}
    {me.can("finance:write") && d.status !== "cancelled" && <Act run={async () => { const i = await api(`orders/${id}/invoice`, "POST", {}); if (i.document?.url) window.open(i.document.url, "_blank", "noopener"); }} done="The invoice is ready">GST invoice</Act>}
    {me.can("returns:write") && !d.store_shipment && ["fulfilled", "partial"].includes(d.fulfillment_status) && <Button onClick={() => newReturn(d)}>Return</Button>}
    {write && open_ && <Button kind="danger" onClick={() => reason("Cancel the order", "cancel", "Booked shipments must be cancelled first.")}>Cancel order</Button>}
  </>}>
    <Load of={o}>{(d) => <>
      {d.address_issues?.map((x: Row | string, i: number) => <Note key={i} t="warn">{typeof x === "string" ? x : x.message}</Note>)}
      {d.cod_confirmation && <CodAnswer d={d} write={write} />}
      <Card title="Deliver to"><p>{d.shipping_address.name}, {d.shipping_address.phone ?? "no phone"}<br />{[d.shipping_address.line1, d.shipping_address.line2, d.shipping_address.landmark].filter(Boolean).join(", ")}<br />{d.shipping_address.city}, {d.shipping_address.state} {d.shipping_address.postal_code}{d.shipping_address.country !== "IN" && <><br /><b>{country(d.shipping_address.country)}</b></>}</p></Card>
      <Card title="Products"><table className="mini"><thead><tr><th>Product</th><th className="num">Pieces</th><th className="num">Price</th><th className="num">Total</th></tr></thead><tbody>{d.items.map((i: Row) => <tr key={i.id}><td>{i.name}<small>{i.sku ?? "No SKU"} · {i.weight_g ? kg(i.weight_g) : "weight not known"}{i.returned_quantity ? ` · ${i.returned_quantity} returned` : ""}</small></td><td className="num">{i.quantity}</td><td className="num">{money(i.unit_price_minor)}</td><td className="num">{money(i.total_minor)}</td></tr>)}</tbody></table>
        {d.box && <p className="actions" style={{ marginTop: 10 }}><span>{d.box.from === "shipment" ? "Sent as" : "To send as"} <b>{packText(d.box)}</b>{d.box.from === "default" && <span className="muted"> (standard box, not measured)</span>}</span>{write && canPack(d) && <Button small onClick={() => editPack(d)}>Change weight and box</Button>}</p>}
        <KV items={[["Shipping", money(d.shipping_minor)], ["Discount", money(d.discount_minor)], ["Total", <b key="t">{money(d.total_minor, d.currency)}</b>], ["Payment", `${label(d.payment_method)}, ${label(d.payment_status).toLowerCase()}`], ["Cash to collect", d.cod_amount_minor ? money(d.cod_amount_minor) : undefined], ["GSTIN of the buyer", d.buyer_gstin || undefined], ["Store", d.channel_name], ["Placed", time(d.placed_at)], ["Tags", d.tags.join(", ") || undefined], ["Note", d.notes || undefined]]} /></Card>
      {d.store_shipment && <StoreShipment s={d.store_shipment} />}
      {(!d.store_shipment || d.shipments.length > 0) && <Card title="Shipments">{d.shipments.length ? <table className="mini"><tbody>{d.shipments.map((s: Row) => <tr key={s.id}><td><Link href={`/shipments?id=${s.id}`}>{s.number}</Link><TestTag on={s.is_test} />{s.direction === "reverse" && <small>Return</small>}</td><td className="mono">{s.awb_numbers.join(", ") || "–"}</td><td>{s.courier_name ?? "–"}</td><td><Chip s={s.status} /></td></tr>)}</tbody></table> : <p className="muted">Nothing is shipped yet.</p>}</Card>}
      {d.customer && <Card title="Buyer" actions={write && <Act kind={d.customer.is_blocked ? "plain" : "danger"} small ask={d.customer.is_blocked ? "New orders of this buyer will be treated normally again." : "New orders of this buyer will be put on hold."} run={() => api(`customers/${d.customer.id}/block`, "POST", { blocked: !d.customer.is_blocked })}>{d.customer.is_blocked ? "Unblock" : "Block buyer"}</Act>}><KV items={[["Orders", d.customer.order_count], ["RTO", d.customer.rto_count], ["Blocked", d.customer.is_blocked ? "Yes" : "No"]]} /></Card>}
      {d.risk?.length > 0 && <Card title="Risk checks">{d.risk.map((r: Row) => <div key={r.id} style={{ marginBottom: 8 }}><b>{label(r.type)}</b> <Chip s={r.label}>{label(r.label)} {pct(r.score)}</Chip><small className="muted" style={{ display: "block" }}>{(r.reasons ?? []).join(" ")}</small></div>)}<p className="muted">These are rule-based estimates from your own delivery history. A person decides.</p></Card>}
      <Card title="History"><ul className="line">{d.history.map((h: Row, i: number) => <li key={i}>{what(h)}{h.data?.reason && <div className="muted">{h.data.reason}</div>}<small>{time(h.created_at)}, {label(h.source).toLowerCase()}</small></li>)}</ul>{d.sync?.some((s: Row) => s.error) && <Note t="bad">Store sync: {d.sync.find((s: Row) => s.error).error}</Note>}</Card>
    </>}</Load>
  </Drawer>;
}

/** Shared by the order and the returns page. */
export async function newReturn(o: Row) {
  const reasons: Record<string, string> = await api("return-reasons");
  const items = o.items.filter((i: Row) => i.fulfilled_quantity > i.returned_quantity);
  if (!items.length) { toast("Nothing in this order can be returned.", "warn"); return; }
  form({
    title: `Return for order ${o.order_number}`, wide: true, button: "Create return", initial: { type: "return", items: items.map((i: Row) => ({ order_item_id: i.id, quantity: 0, reason_code: "size_or_fit" })) },
    fields: [{ name: "type", label: "The buyer wants", type: "select", required: true, options: [["return", "Money back"], ["exchange", "Another piece (exchange)"]] }, { name: "items", label: "Products", type: "custom", render: (v: Row[], set) => <div className="rows">{items.map((i: Row, n: number) => <div key={i.id} className="rowline" style={{ gridTemplateColumns: "1.6fr 80px 1fr" }}><span>{i.name}<small className="muted"> ({i.fulfilled_quantity - i.returned_quantity} possible)</small></span><input aria-label="Pieces" type="number" min={0} max={i.fulfilled_quantity - i.returned_quantity} value={v[n].quantity} onChange={(e) => set(v.map((x, k) => (k === n ? { ...x, quantity: Number(e.target.value) } : x)))} /><select aria-label="Reason" value={v[n].reason_code} onChange={(e) => set(v.map((x, k) => (k === n ? { ...x, reason_code: e.target.value } : x)))}>{Object.entries(reasons).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></div>)}</div> }],
    submit: (v) => { const l = v.items.filter((x: Row) => x.quantity > 0); if (!l.length) throw new Error("Enter how many pieces come back."); return api("returns", "POST", { order_id: o.id, type: v.type, items: l }); }, done: "The return is created",
  });
}
