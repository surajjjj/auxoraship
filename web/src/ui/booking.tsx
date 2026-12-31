"use client";

import { useEffect, useState } from "react";
import { api, changed, useGet, type Row } from "@/lib/api";
import { kg, money, num, pct } from "@/lib/format";
import { Button, Load, Modal, Note, Skeleton, TestTag, open, toast } from "./kit";

export type Pack = { weight_g: number; length_mm: number; width_mm: number; height_mm: number; items?: Row[] };

/** Box sizes in cm and grams. */
export function Packs({ value, set, fixed }: { value: Pack[]; set: (p: Pack[]) => void; fixed?: boolean }) {
  const change = (i: number, k: keyof Pack, v: number) => set(value.map((p, n) => (n === i ? { ...p, [k]: v } : p)));
  return <div className="rows">
    {value.map((p, i) => <div key={i} className="rowline" style={{ gridTemplateColumns: "1.2fr 1fr 1fr 1fr auto" }}>
      {([["weight_g", "Weight (g)", 1], ["length_mm", "Length (cm)", 10], ["width_mm", "Width (cm)", 10], ["height_mm", "Height (cm)", 10]] as const).map(([k, n, m]) => <label key={k} className="field"><small>{n}</small><input type="number" min={0} step="any" value={p[k] ? p[k] / m : ""} onChange={(e) => change(i, k, Math.round(Number(e.target.value) * m))} /></label>)}
      {!fixed && value.length > 1 ? <Button small aria-label="Remove this box" onClick={() => set(value.filter((_, n) => n !== i))}>×</Button> : <span />}
    </div>)}
    {!fixed && <div><Button small onClick={() => set([...value, { weight_g: 500, length_mm: 200, width_mm: 150, height_mm: 100, items: [] }])}>Add a box</Button></div>}
  </div>;
}

/** Prices side by side. Couriers without a price stay visible, with their reason. */
export function Quotes({ r, value, set }: { r: Row; value?: string; set?: (id: string) => void }) {
  if (!r.quotes.length) return <Note t="warn">No courier is connected yet. Connect your own courier account under Settings, API and connections. Then its price shows here.</Note>;
  return <div className="rows">
    <p className="muted">Actual weight {kg(r.actual_weight_g)}, by size {kg(r.volumetric_weight_g)}{r.zone && `, zone ${r.zone}`}. {r.suggestion && <>Advice: {r.suggestion.why}</>}</p>
    {r.wallet && <p>{r.wallet.mode === "exempt" ? <>This company does not have to recharge. Wallet: <b>{money(r.wallet.available_minor)}</b></> : <>You can spend <b>{money(r.wallet.available_minor)}</b> from your wallet. It is charged only when the courier confirms.</>}</p>}
    {r.quotes.map((q: Row) => { const ok = q.status === "quoted"; return <label key={q.id} className={`choice ${ok ? "" : "off"}`} style={set ? undefined : { cursor: "default" }}>
      {set ? <input type="radio" name="quote" disabled={!ok} checked={value === q.id} onChange={() => set(q.id)} /> : <span />}
      <span><b>{q.courier_name}</b> {q.service_name !== q.courier_name && q.service_name} <TestTag on={q.is_test} />{r.suggestion?.quote_id === q.id && <span className="chip ok" style={{ marginLeft: 6 }}>Advised</span>}{q.labels.filter((l: string) => l !== "recommended").map((l: string) => <span key={l} className="chip" style={{ marginLeft: 6 }}>{l}</span>)}
        <small>{ok ? <>{q.eta_days ? `${num(q.eta_days)} days` : "Delivery time not given"} · charged for {kg(q.chargeable_weight_g)} · {q.delivery_success_rate === null ? "no delivery history yet" : `${pct(q.delivery_success_rate)} delivered, ${pct(q.rto_rate)} RTO in 90 days`} · {q.source === "rate_card" ? "from your rate card" : "price from the courier"}</> : q.error || "This courier does not serve this route."}</small></span>
      <span className="right">{ok ? <><b>{money(q.wallet_price_minor ?? q.total_minor, q.currency)}</b>{q.wallet_price_minor !== null && q.wallet_price_minor !== undefined ? <small className={r.wallet?.mode === "prepaid" && q.wallet_price_minor > r.wallet.available_minor ? "bad-text" : "muted"}>{r.wallet?.mode === "prepaid" && q.wallet_price_minor > r.wallet.available_minor ? "more than your wallet has" : "from your wallet, with GST"}</small> : <small className="muted">freight {money(q.freight_minor)}{q.cod_fee_minor ? `, COD ${money(q.cod_fee_minor)}` : ""}{q.surcharge_minor ? `, extra ${money(q.surcharge_minor)}` : ""}, GST {money(q.tax_minor)}</small>}</> : "–"}</span>
    </label>; })}
  </div>;
}

function Choose({ r, busy, back, book }: { r: Row; busy: boolean; back?: () => void; book: (quote: string, reason: string | null) => void }) {
  const [id, set] = useState<string>(r.suggestion?.quote_id ?? "");
  const [reason, setReason] = useState("");
  const other = !!id && !!r.suggestion && id !== r.suggestion.quote_id;
  return <div className="rows">
    <Quotes r={r} value={id} set={set} />
    {other && <label className="field"><b style={{ color: "inherit" }}>Why not the advised courier?</b><input value={reason} maxLength={300} onChange={(e) => setReason(e.target.value)} placeholder="This is saved with the shipment" /></label>}
    <div className="form-foot">{back && <Button onClick={back}>Back</Button>}<Button kind="main" busy={busy} disabled={!id || (other && !reason.trim())} onClick={() => book(id, other ? reason.trim() : null)}>Book this courier</Button></div>
  </div>;
}

/** Bookings run in the background. This waits for the courier's answer and says it, and never says "booked" before that. */
const said = async (s: Row) => {
  if (s.status === "booking") toast(`${s.number}: asking the courier…`);
  for (let i = 0; i < 20 && s.status === "booking"; i++) {
    await new Promise((r) => setTimeout(r, i < 5 ? 700 : 2000));
    s = await api(`shipments/${s.id}`).catch(() => s);
  }
  changed();
  if (["booked", "pickup_scheduled"].includes(s.status)) toast(`${s.number} is booked. AWB ${s.awb_numbers.join(", ")}.`);
  else if (s.status === "booking_failed") toast(`${s.number}: ${s.booking_error?.message ?? "the courier refused the booking."}`, "bad");
  else if (s.status === "booking") toast(`${s.number}: the courier has not answered yet. The Shipments page shows the result.`, "warn");
  else toast(`${s.number}: the courier gave no clear answer. Open the shipment to check it.`, "warn");
};

function Ship({ order, close, done }: { order: Row; close: () => void; done?: (s: Row) => void }) {
  const plan = useGet(`orders/${order.id}/plan`);
  const wh = useGet("warehouses?limit=200");
  const [packs, setPacks] = useState<Pack[] | null>(null);
  const [w, setW] = useState("");
  const [r, setR] = useState<Row | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState("");
  const list: Row[] = (wh.data?.data ?? []).filter((x: Row) => x.is_active);
  const from = list.find((x) => x.id === (w || order.warehouse_id)) ?? list[0];
  const boxes = packs ?? plan.data?.packages ?? [];
  const body = boxes.map((p: Pack) => ({ ...p, items: p.items ?? [] }));
  const run = async (f: () => Promise<void>) => { setBusy(true); setErr(""); try { await f(); } catch (e) { setErr((e as Error).message); } finally { setBusy(false); } };
  const compare = () => run(async () => setR(await api("rates/compare", "POST", { order_id: order.id, origin: { postal_code: from.postal_code, country: "IN" }, destination: { postal_code: order.shipping_address.postal_code ?? "", country: order.shipping_address.country }, packages: boxes.map(({ weight_g, length_mm, width_mm, height_mm }: Pack) => ({ weight_g, length_mm, width_mm, height_mm })), payment_method: order.cod_amount_minor > 0 ? "cod" : "prepaid", cod_amount_minor: order.cod_amount_minor, declared_value_minor: order.total_minor, currency: order.currency }, true)));
  const book = (q: string, reason: string | null) => run(async () => { const s = await api("shipments", "POST", { order_id: order.id, warehouse_id: from.id, packages: body, rate_quote_id: q, override_reason: reason }); said(s); close(); done?.(s); });
  const several = boxes.length > 1;
  return <Modal title={`Assign a courier to order ${order.order_number}`} wide onClose={close}>
    {err && <Note t="bad">{err}</Note>}
    {order.store_shipment && <Note>Your store still has this order and ships it through {order.store_shipment.by || "its own courier"}. The store is asked first. If it has already sent the order, nothing is booked here.</Note>}
    <Load of={plan}>{(p) => r ? <Choose r={r} busy={busy} back={() => setR(null)} book={book} /> : p.packages.length === 0 || !Object.values(p.left as Record<string, number>).some((n) => n > 0) ? <Note>Every item of this order already has a shipment.</Note> : <div className="rows">
      {!wh.data ? <Skeleton rows={1} /> : !from ? <Note t="warn">Add a warehouse first.</Note> : <label className="field"><span>Send from</span><select value={from.id} onChange={(e) => setW(e.target.value)}>{list.map((x) => <option key={x.id} value={x.id}>{x.name} ({x.postal_code})</option>)}</select></label>}
      <p>To {order.shipping_address.name}, {order.shipping_address.city} {order.shipping_address.postal_code}. {order.cod_amount_minor > 0 ? <b>Collect {money(order.cod_amount_minor)}</b> : "Prepaid."}</p>
      <Packs value={boxes} set={setPacks} />
      {several && <Contents order={order} left={p.left} boxes={boxes} set={setPacks} />}
      <div className="form-foot"><Button kind="main" busy={busy} disabled={!from || boxes.some((b: Pack) => !b.weight_g || !b.length_mm || !b.width_mm || !b.height_mm)} onClick={compare}>Compare prices</Button></div>
    </div>}</Load>
  </Modal>;
}

/** With more than one box, says which piece goes where. */
function Contents({ order, left, boxes, set }: { order: Row; left: Record<string, number>; boxes: Pack[]; set: (p: Pack[]) => void }) {
  const at = (b: number, i: string) => boxes[b].items?.find((x) => x.order_item_id === i)?.quantity ?? 0;
  const put = (b: number, i: string, n: number) => set(boxes.map((p, k) => (k === b ? { ...p, items: [...(p.items ?? []).filter((x) => x.order_item_id !== i), ...(n > 0 ? [{ order_item_id: i, quantity: n }] : [])] } : p)));
  return <table className="mini"><thead><tr><th>What goes where</th><th className="num">To ship</th>{boxes.map((_, b) => <th key={b} className="num">Box {b + 1}</th>)}</tr></thead><tbody>
    {order.items.filter((i: Row) => left[i.id] > 0).map((i: Row) => <tr key={i.id}><td>{i.name}</td><td className="num">{left[i.id]}</td>{boxes.map((_, b) => <td key={b} className="num"><input type="number" min={0} max={left[i.id]} style={{ width: 70 }} value={at(b, i.id)} onChange={(e) => put(b, i.id, Number(e.target.value))} /></td>)}</tr>)}
  </tbody></table>;
}
export const shipOrder = (order: Row, done?: (s: Row) => void) => open((close) => <Ship order={order} close={close} done={done} />);

/** Books a shipment that exists already: a draft, or one that a courier refused. */
function Rebook({ s, close }: { s: Row; close: () => void }) {
  const [r, setR] = useState<Row | null>(null);
  const [err, setErr] = useState("");
  const [busy, setBusy] = useState(false);
  useEffect(() => { api(`shipments/${s.id}/compare`, "POST", {}, true).then(setR, (e) => setErr(e.message)); }, [s.id]);
  return <Modal title={`Book ${s.number}`} wide onClose={close}>{err && <Note t="bad">{err}</Note>}{r ? <Choose r={r} busy={busy} book={async (rate_quote_id, override_reason) => { setBusy(true); setErr(""); try { said(await api(`shipments/${s.id}/book`, "POST", { rate_quote_id, override_reason })); close(); changed(); } catch (e) { setErr((e as Error).message); setBusy(false); } }} /> : !err && <Skeleton />}</Modal>;
}
export const bookShipment = (s: Row) => open((close) => <Rebook s={s} close={close} />);
