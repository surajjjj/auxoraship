"use client";

import Link from "next/link";
import { useState } from "react";
import { api, changed, useGet, type Row } from "@/lib/api";
import { box, kg, label, money } from "@/lib/format";
import { Button, Chip, Modal, Note, Skeleton, TestTag, form, open, toast, watchJob } from "./kit";

const GUESS: Record<string, string> = { default: "Nobody set a weight and size, so your standard box is used.", weight: "The weight comes from the products. Nobody set a size, so your standard box is used." };
/** The box of an order. A size that nobody measured says so. */
export const Pack = ({ b }: { b?: Row | null }) => !b ? <>–</> : <>{kg(b.weight_g)}<small title={GUESS[b.from]}>{box(b)}{b.boxes > 1 ? `, ${b.boxes} boxes` : ""}{GUESS[b.from] && <> <i>standard</i></>}</small></>;
export const packText = (b?: Row | null) => (b ? `${kg(b.weight_g)}, ${box(b)}` : "");

const at = (s?: Row | null) => s && !["cancelled", "draft", "booking_failed"].includes(s.status);
/** Why no courier can be assigned now, or null when it can. */
export const notNow = (o: Row): string | null => {
  if (at(o.shipment) && o.fulfillment_status !== "partial") return "has a courier already";
  if (o.store_shipment) return o.status === "processing" && o.store_shipment.state === "waiting" && !o.store_shipment.awb ? null : "shipped by the store";
  return o.status === "ready" || (o.status === "processing" && o.fulfillment_status !== "fulfilled") ? null : { new: "address or warehouse to correct", on_hold: "on hold" }[o.status as string] ?? label(o.status).toLowerCase();
};
export const canPack = (o: Row) => !at(o.shipment) && !["cancelled", "completed"].includes(o.status);

const SIZE = [{ name: "package.weight_g", label: "Weight in grams", type: "number" as const, min: 1 }, { name: "package.length_mm", label: "Length", type: "cm" as const, half: true }, { name: "package.width_mm", label: "Width", type: "cm" as const, half: true }, { name: "package.height_mm", label: "Height", type: "cm" as const, half: true }];
export const editPack = (o: Row) => form({ title: `Box of order ${o.order_number}`, intro: "The courier price and the label use this weight and size.", initial: { package: o.box }, fields: SIZE.map((f) => ({ ...f, label: f.type === "cm" ? `${f.label} in cm` : f.label, required: true })), submit: (v) => api(`orders/${o.id}`, "PATCH", { package: v.package }), done: "The box is saved" });
export const editPacks = (rows: Row[]) => form({ title: `Box for ${rows.length} orders`, intro: "Every chosen order gets these values. What you leave empty stays as it is.", fields: SIZE.map((f) => ({ ...f, label: f.type === "cm" ? `${f.label} in cm` : f.label })), button: "Set for all", submit: async (v) => {
  const p = Object.fromEntries(Object.entries(v.package ?? {}).filter(([, x]) => x));
  if (!Object.keys(p).length) throw new Error("Fill in a weight or a size.");
  many("Setting the box", await api("orders/bulk", "POST", { ids: rows.map((r) => r.id), action: "package", package: p }), rows.length);
} });
/** The answer of a bulk change that is finished already. */
export const many = (title: string, r: Row, total: number) => watchJob(title, { id: "done", status: r.failed ? (r.succeeded ? "partly_failed" : "failed") : "completed", total, ...r });

/** Couriers that are connected and switched on. */
export function Couriers({ value, set }: { value: string; set: (id: string) => void }) {
  const s = useGet("courier-services");
  const list: Row[] = (s.data?.data ?? []).filter((x: Row) => x.is_enabled);
  if (s.error) return <Note t="bad">{s.error.message}</Note>;
  if (!s.data) return <Skeleton rows={2} />;
  if (!list.length) return <NoCourier />;
  return <div className="rows">
    <label className="choice"><input type="radio" name="courier" checked={value === ""} onChange={() => set("")} /><span><b>Automatic</b><small>The best courier for each order, by your courier rules</small></span><span /></label>
    {list.map((x) => <label key={x.id} className="choice"><input type="radio" name="courier" checked={value === x.id} onChange={() => set(x.id)} /><span><b>{x.courier_name}</b> {x.name !== x.courier_name && x.name} <TestTag on={x.is_test} /><small>{label(x.mode)}{x.supports_cod ? ", takes cash on delivery" : ", prepaid only"}{x.max_weight_g ? `, up to ${kg(x.max_weight_g)}` : ""}</small></span><span /></label>)}
  </div>;
}
const NoCourier = () => <Note t="warn">No courier is connected yet. Connect your own account once, for example Delhivery, Shadowfax, Amazon Shipping or Ekart. Then you can assign orders here. <Link href="/settings?tab=connections">Connect a courier</Link></Note>;

function Assign({ rows, close }: { rows: Row[]; close: () => void }) {
  const [id, set] = useState(""); const [busy, setBusy] = useState(false); const [err, setErr] = useState("");
  const s = useGet("courier-services"); const ready = (s.data?.data ?? []).some((x: Row) => x.is_enabled);
  const good = rows.filter((r) => !notNow(r)); const store = good.filter((r) => r.store_shipment);
  const cod = good.reduce((a, r) => a + r.cod_amount_minor, 0);
  const go = async () => { setBusy(true); setErr(""); try { const j = await api("shipments/bulk-book", "POST", { ids: good.map((r) => r.id), courier_service_id: id || null }); close(); watchJob("Asking the couriers", j, undefined, "The requests are sent. An order is booked only when its AWB number shows in the list, usually within a minute."); } catch (e) { setErr((e as Error).message); setBusy(false); } };
  return <Modal title={rows.length === 1 ? `Assign a courier to ${rows[0].order_number}` : `Assign a courier to ${rows.length} orders`} wide onClose={close} foot={<><Button onClick={close}>Close</Button><Button kind="main" busy={busy} disabled={!good.length || !ready} onClick={go}>{good.length === 1 ? "Assign 1 order" : `Assign ${good.length} orders`}</Button></>}>
    {err && <Note t="bad">{err}</Note>}
    <Couriers value={id} set={set} />
    {store.length > 0 && <Note>{store.length === 1 ? "1 order is" : `${store.length} orders are`} still with your store, which ships through {store[0].store_shipment.by || "its own courier"}. The store is asked first. An order that it has already sent is refused here, so nothing leaves twice.</Note>}
    <h3 style={{ margin: "16px 0 6px" }}>{good.length} to assign, {kg(good.reduce((a, r) => a + (r.box?.weight_g ?? 0), 0))} in all{cod > 0 && <>, {money(cod)} to collect</>}</h3>
    <div className="scroll" style={{ maxHeight: 300, overflow: "auto" }}><table className="mini"><thead><tr><th>Order</th><th>To</th><th>Weight and box</th><th>Payment</th></tr></thead><tbody>{rows.map((r) => { const why = notNow(r); return <tr key={r.id} style={why ? { opacity: .6 } : undefined}><td>{r.order_number}</td><td>{r.shipping_address?.city}<small>{r.shipping_address?.postal_code}</small></td><td><Pack b={r.box} /></td><td>{why ? <Chip t="warn">{why}</Chip> : r.cod_amount_minor ? <>COD {money(r.cod_amount_minor)}</> : "Prepaid"}</td></tr>; })}</tbody></table></div>
  </Modal>;
}
export const assign = (rows: Row[]) => rows.length > 500 ? toast("Choose at most 500 orders.", "bad") : void open((close) => <Assign rows={rows} close={close} />);

export const printLabels = async (ids: string[]) => { try { watchJob("Making labels", await api("labels", "POST", { ids }, true)); } catch (e) { toast((e as Error).message, "bad"); } };
export const cancelShipments = (ids: string[]) => void open((close) => <Sure n={ids.length} close={close} go={async () => watchJob("Cancelling couriers", await api("shipments/bulk-cancel", "POST", { ids }), undefined, "The requests are sent. A parcel is cancelled when the courier confirms it and its status changes.")} />);
function Sure({ n, close, go }: { n: number; close: () => void; go: () => Promise<void> }) {
  const [busy, setBusy] = useState(false);
  return <Modal title="Cancel the courier" onClose={close} foot={<><Button onClick={close}>Keep them</Button><Button kind="danger" busy={busy} onClick={async () => { setBusy(true); try { await go(); close(); } catch (e) { toast((e as Error).message, "bad"); setBusy(false); } }}>Cancel the courier</Button></>}><p>The courier is asked to cancel {n === 1 ? "this parcel" : `the parcels of these ${n} rows`}. A parcel that is already picked up cannot be cancelled. The orders stay, and you can assign another courier.</p></Modal>;
}

/** One switch for the automation rule that assigns new orders. The rule itself is also listed under Automation. */
const RULE = "Assign couriers by itself";
export function AutoAssign() {
  const got = useGet("automation-rules?limit=200"); const rule: Row | undefined = (got.data?.data ?? []).find((r: Row) => r.name === RULE);
  const on = rule?.status === "active";
  return <Button disabled={!got.data} onClick={() => open((close) => <Auto rule={rule} on={on} close={close} />)}>Auto assign: {on ? "On" : "Off"}</Button>;
}
function Auto({ rule, on, close }: { rule?: Row; on: boolean; close: () => void }) {
  const old = rule?.definition.actions ?? [];
  const [id, set] = useState<string>(old.find((a: Row) => a.type === "book_shipment")?.courier_service_id ?? "");
  const [busy, setBusy] = useState(false); const [err, setErr] = useState("");
  const s = useGet("courier-services"); const ready = (s.data?.data ?? []).some((x: Row) => x.is_enabled);
  const run = async (f: () => Promise<unknown>) => { setBusy(true); setErr(""); try { await f(); changed(); close(); } catch (e) { setErr((e as Error).message); setBusy(false); } };
  const save = () => run(async () => {
    const body = { name: RULE, priority: rule?.priority ?? 200, trigger_event: "order.created", definition: { conditions: { all: [{ field: "destination.address_quality", op: "eq", value: "ok" }] }, actions: [{ type: "book_shipment", ...(id ? { courier_service_id: id } : {}) }] } };
    const r = await api(rule ? `automation-rules/${rule.id}` : "automation-rules", rule ? "PUT" : "POST", body);
    if (!on) await api(`automation-rules/${r.id}/status`, "POST", { status: "active" });
    toast("New orders now get a courier by themselves");
  });
  return <Modal title="Assign new orders automatically" onClose={close} foot={<>{on && <Button busy={busy} onClick={() => run(async () => { await api(`automation-rules/${rule!.id}/status`, "POST", { status: "paused" }); toast("Automatic assigning is off"); })}>Switch off</Button>}<Button kind="main" busy={busy} disabled={!ready} onClick={save}>{on ? "Save" : "Switch on"}</Button></>}>
    {err && <Note t="bad">{err}</Note>}
    <p>As soon as an order arrives with a correct address, a courier is booked for it. Orders that are here already are not touched.</p>
    <Couriers value={id} set={set} />
  </Modal>;
}
