"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { api, useGet, type Loaded, type Row } from "@/lib/api";
import { box, day, kg, label, money, time, today } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Act, Button, Card, Chip, Copy, Drawer, Empty, Head, KV, Load, Mono, Note, Stops, Tabs, TestTag, form, toast, useUrl, watchJob } from "@/ui/kit";
import { DataTable, chipCol, opts } from "@/ui/table";
import { bookShipment } from "@/ui/booking";

const labels = async (ids: string[]) => { try { watchJob("Printing labels", await api("labels", "POST", { ids }, true)); } catch (e) { toast((e as Error).message, "bad"); } };
const GROUPS: [string, string, string[]][] = [["booked,pickup_scheduled", "Waiting for pickup", ["booked", "pickup_scheduled"]], ["picked_up,in_transit", "On the way", ["picked_up", "in_transit"]], ["out_for_delivery", "Out for delivery", ["out_for_delivery"]], ["ndr", "NDR", ["ndr"]], ["delivered", "Delivered", ["delivered"]], ["rto_initiated,rto_in_transit,rto_delivered", "RTO", ["rto_initiated", "rto_in_transit", "rto_delivered"]], ["booking_failed,booking_unknown,booking,draft", "Booking problems", ["booking_failed", "booking_unknown", "booking", "draft"]], ["cancelled,cancel_requested", "Cancelled", ["cancelled", "cancel_requested"]]];

export function Shipments() {
  const url = useUrl(); const me = useMe();
  const counts = useGet<Record<string, number>>("shipments/counts", 60000);
  const svc = useGet(me.can("rates:read") ? "courier-services" : null); const wh = useGet(me.can("inventory:read") ? "warehouses?limit=200" : null);
  const c = counts.data ?? {}; const write = me.can("shipments:write");
  const accounts = [...new Map((svc.data?.data ?? []).map((s: Row) => [s.integration_account_id, s.account_label])).entries()] as [string, string][];
  return <>
    <Head title="Shipments" sub="Every parcel with its real courier status." />
    <DataTable screen="shipments" endpoint="shipments" search="AWB, shipment or order number" onRow={(r) => url.set({ id: r.id })}
      status={{ key: "status", items: [{ value: "", label: "All" }, ...GROUPS.map(([v, l, s]) => ({ value: v, label: l, count: s.reduce((a, k) => a + (c[k] ?? 0), 0) }))] }}
      filters={[{ key: "integration_account_id", label: "Courier", options: accounts }, { key: "warehouse_id", label: "Warehouse", options: (wh.data?.data ?? []).map((w: Row) => [w.id, w.name]) }, { key: "payment_method", label: "Payment", options: opts("cod prepaid") }, { key: "direction", label: "Direction", options: [["forward", "To the buyer"], ["reverse", "Return"]] }, { key: "exceptions", label: "Problems", options: [["1", "Only parcels to check"]] }]}
      columns={[
        { key: "number", label: "Shipment", get: (r) => r.number, cell: (r) => <>{r.number}<TestTag on={r.is_test} /></> }, { key: "awb", label: "AWB", get: (r) => r.awb_numbers.join(" "), cell: (r) => r.awb_numbers.length ? <Mono>{r.awb_numbers.join(", ")}</Mono> : r.booking_error ? <span className="bad-text">{r.booking_error.message}</span> : "–" },
        { key: "order_number", label: "Order", cell: (r) => <Link href={`/orders?id=${r.order_id}`}>{r.order_number}</Link> }, chipCol(), { key: "courier_name", label: "Courier", get: (r) => r.courier_name, cell: (r) => <>{r.courier_name ?? "–"}<small>{r.service_name}</small></> },
        { key: "cod", label: "To collect", num: true, get: (r) => r.cod_amount_minor / 100, cell: (r) => r.cod_amount_minor ? money(r.cod_amount_minor) : "Prepaid" }, { key: "weight", label: "Weight", num: true, get: (r) => r.chargeable_weight_g, cell: (r) => kg(r.chargeable_weight_g) },
        { key: "promised_delivery_on", label: "Expected", get: (r) => day(r.promised_delivery_on) }, { key: "last_tracked_at", label: "Last checked", get: (r) => time(r.last_tracked_at), off: true }, { key: "delivered_at", label: "Delivered", get: (r) => time(r.delivered_at), off: true }, { key: "created_at", label: "Created", get: (r) => time(r.created_at) },
      ]}
      bulk={[{ label: "Print labels", run: labels }, ...(write ? [{ label: "Ask for pickup", run: (_: string[], rows: Row[]) => group(rows, "pickup") }, { label: "Make manifest", run: (_: string[], rows: Row[]) => group(rows, "manifest") }, { label: "Book couriers", run: async (ids: string[]) => { try { watchJob("Booking couriers", await api("shipments/bulk-book", "POST", { ids })); } catch (e) { toast((e as Error).message, "bad"); } } }] : [])]}
      empty={<Empty title="No shipments yet"><p>Choose orders that are ready and book a courier.</p><Link className="btn main" href="/orders?status=ready">See ready orders</Link></Empty>} />
    {url.get("id") && <Shipment key={url.get("id")} id={url.get("id")} close={() => url.set({ id: null })} />}
  </>;
}

/** A pickup or manifest belongs to one warehouse and one courier account. */
function group(rows: Row[], kind: "pickup" | "manifest") {
  const keys = new Set(rows.map((r) => r.warehouse_id + r.integration_account_id));
  if (keys.size !== 1 || !rows[0].integration_account_id) { toast("Choose booked shipments of one warehouse and one courier.", "warn"); return; }
  const base = { warehouse_id: rows[0].warehouse_id, integration_account_id: rows[0].integration_account_id, shipment_ids: rows.map((r) => r.id) };
  if (kind === "manifest") { api("manifests", "POST", base).then((m) => { toast(`Manifest ${m.number} is made`); location.assign("/pickups?tab=manifests"); }, (e) => toast(e.message, "bad")); return; }
  form({ title: `Pickup for ${rows.length} shipments`, intro: rows[0].courier_name, initial: { pickup_date: today() }, fields: [{ name: "pickup_date", label: "Day", type: "date", required: true }, { name: "slot_start", label: "From", type: "time", half: true }, { name: "slot_end", label: "To", type: "time", half: true }], button: "Ask for pickup", submit: (v) => api("pickups", "POST", { ...base, ...v }), done: (p) => toast(p.status === "failed" ? "The courier did not accept the pickup." : "The pickup is requested", p.status === "failed" ? "bad" : "ok") });
}

function Shipment({ id, close }: { id: string; close: () => void }) {
  const s = useGet(`shipments/${id}`); const d = s.data;
  const wait = d && ["booking", "cancel_requested"].includes(d.status);
  const { reload } = s;
  useEffect(() => { if (!wait) return; const t = setInterval(reload, 2500); return () => clearInterval(t); }, [wait, reload]);
  return <Drawer title={d ? <>{d.number} <Chip s={d.status} /><TestTag on={d.is_test} /></> : "Shipment"} onClose={close} actions={d && <Actions d={d} />}><Load of={s}>{(d) => <Body d={d} />}</Load></Drawer>;
}

function Actions({ d }: { d: Row }) {
  const me = useMe(); const p = `shipments/${d.id}`; const write = me.can("shipments:write");
  const label_ = d.documents.find((x: Row) => x.type === "label");
  return <>
    {write && ["draft", "booking_failed"].includes(d.status) && <Button kind="main" onClick={() => bookShipment(d)}>{d.status === "draft" ? "Book a courier" : "Try again"}</Button>}
    {d.awb_numbers.length > 0 && !["cancelled"].includes(d.status) && (label_ ? <a className="btn main" href={label_.url} target="_blank" rel="noreferrer">Print label</a> : <Button kind="main" onClick={() => labels([d.id])}>Print label</Button>)}
    {d.awb_numbers.length > 0 && !d.is_test && <Act run={() => api(`${p}/refresh-tracking`, "POST", {})} done="The tracking is up to date">Check tracking now</Act>}
    {write && d.is_test && d.awb_numbers.length > 0 && !["cancelled", "delivered", "rto_delivered"].includes(d.status) && <Button onClick={() => form({ title: "Add a test scan", intro: "Only for test shipments. Use it to see how the panel reacts.", fields: [{ name: "status", label: "The courier says", type: "select", required: true, options: opts("picked_up in_transit out_for_delivery ndr delivered rto_initiated rto_in_transit rto_delivered lost damaged") }, { name: "location", label: "Place" }, { name: "remarks", label: "Remark" }], button: "Add scan", submit: (v) => api(`${p}/test-scan`, "POST", v) })}>Test scan</Button>}
    {write && ["draft", "booked", "pickup_scheduled", "booking_failed"].includes(d.status) && <Act kind="danger" ask={d.awb_numbers.length ? "The courier is asked to cancel this AWB. It stays open until the courier agrees." : "This shipment is removed from the order."} run={() => api(`${p}/cancel`, "POST", {})}>Cancel shipment</Act>}
  </>;
}

function Body({ d }: { d: Row }) {
  const me = useMe(); const p = `shipments/${d.id}`; const w = me.can("shipments:write");
  return <>
    <Stops s={d.status} />
    {d.status === "booking" && <Note>The booking is with the courier. This page updates by itself.</Note>}
    {d.booking_error && d.status === "booking_failed" && <Note t="bad">The courier refused: {d.booking_error.message}</Note>}
    {d.status === "booking_unknown" && <Note t="warn"><p><b>The courier did not give a clear answer.</b> The parcel may or may not be booked, so it is not booked again by itself. This avoids two AWBs and two charges.</p>{w && <p className="actions" style={{ marginTop: 8 }}>
      <Act kind="main" run={() => api(`${p}/resolve`, "POST", { action: "ask" })} done="The courier answered">Ask the courier again</Act>
      <Button onClick={() => form({ title: "I have the AWB", intro: "Copy it from the courier's own panel.", fields: [{ name: "awb_numbers", label: "AWB numbers", type: "list", required: true }], submit: (v) => api(`${p}/resolve`, "POST", { ...v, action: "awb" }), done: "Saved" })}>I have the AWB</Button>
      <Button onClick={() => form({ title: "It was not booked", intro: "First check the courier's own panel for the reference " + d.number + ".", fields: [{ name: "note", label: "How did you check?", type: "area", required: true, help: "At least 10 characters. This goes into the audit log." }], submit: (v) => api(`${p}/resolve`, "POST", { ...v, action: "not_booked" }), done: "You can book it again now" })}>It was not booked</Button></p>}</Note>}
    {d.exceptions.filter((x: Row) => x.status !== "resolved").map((x: Row) => <Note key={x.id} t="warn"><b>{label(x.type)}</b>: {x.detail} {w && x.type !== "booking_unknown" && <Act small run={() => api(`exceptions/${x.id}/resolve`, "POST", {})}>It is solved</Act>}</Note>)}
    <Card><KV items={[["AWB", d.awb_numbers.length ? <Mono key="a">{d.awb_numbers.join(", ")}</Mono> : null], ["Courier", d.courier_name && `${d.courier_name}, ${d.service_name}`], ["Order", <Link key="o" href={`/orders?id=${d.order_id}`}>{d.order_number}</Link>], ["To collect", d.cod_amount_minor ? money(d.cod_amount_minor) : "Prepaid"], ["Charged weight", kg(d.chargeable_weight_g)], ["Expected", day(d.promised_delivery_on)], ["Booked", time(d.provider_confirmed_at)], ["Last checked", time(d.last_tracked_at)], ["E-way bill", d.eway_bill_number ?? undefined]]} />
      {d.tracking_url && d.awb_numbers.length > 0 && <><p className="muted" style={{ marginTop: 12 }}>Tracking page for the buyer</p><Copy value={d.tracking_url} /></>}</Card>
    <Card title="Tracking">{d.events.length ? <ul className="line">{d.events.map((e: Row, i: number) => <li key={i}><b>{label(e.canonical_status)}</b>{e.location && `, ${e.location}`}<div>{e.provider_status}{e.remarks && `. ${e.remarks}`}</div><small>{time(e.occurred_at)}, {({ poll: "checked by Auxoraship", webhook: "sent by the courier", manual: "written by your team" } as Record<string, string>)[e.source] ?? label(e.source).toLowerCase()}</small></li>)}</ul> : <p className="muted">No scan from the courier yet.</p>}</Card>
    <Card title="Boxes">{d.packages.map((x: Row) => <div key={x.id} style={{ marginBottom: 10 }}><b>Box {x.sequence}</b> <Mono>{x.barcode}</Mono> · {kg(x.weight_g)} · {box(x)} {x.packed_at && <Chip t="ok">Packed</Chip>}<div className="muted">{x.items.map((i: Row) => `${i.quantity} × ${i.name}`).join(", ")}</div></div>)}<p className="muted">To {d.shipping_address.name}, {[d.shipping_address.line1, d.shipping_address.line2, d.shipping_address.city, d.shipping_address.postal_code].filter(Boolean).join(", ")}</p></Card>
    {d.charges.length > 0 && <Card title="Cost"><table className="mini"><tbody>{d.charges.map((c: Row, i: number) => <tr key={i}><td>{label(c.charge_type ?? c.type)}<small>{label(c.stage)}</small></td><td className="num">{money(c.amount_minor)}</td></tr>)}</tbody></table></Card>}
    <Card title="Papers">{d.documents.length ? d.documents.map((x: Row) => <div key={x.id}><a href={x.url} target="_blank" rel="noreferrer">{label(x.type)}</a> <span className="muted">{x.source === "auxoraship" ? "made by Auxoraship" : "from the courier"}, {time(x.created_at)}</span></div>) : <p className="muted">Papers appear after the booking.</p>}</Card>
    {d.decision && <Card title="Why this courier"><p>{d.decision.is_manual_override ? `A person chose it: ${d.decision.override_reason}` : d.decision.explanation?.why}</p></Card>}
    <Card title="Booking attempts">{d.attempts.length ? <table className="mini"><tbody>{d.attempts.map((a: Row) => <tr key={a.attempt}><td>{a.attempt}</td><td><Chip s={a.status} /></td><td>{a.error_message}</td><td>{time(a.created_at)}</td></tr>)}</tbody></table> : <p className="muted">Not booked yet.</p>}</Card>
  </>;
}

export function Pickups() {
  const me = useMe(); const w = me.can("shipments:write");
  return <><Head title="Pickups and manifests" sub="Choose shipments on the Shipments page to ask for a pickup or make a manifest." />
    <Tabs tabs={[{ id: "pickups", label: "Pickups", body: () => <DataTable screen="pickups" endpoint="pickups" filters={[{ key: "status", label: "Status", options: opts("requested confirmed failed completed missed cancelled") }]} columns={[{ key: "pickup_date", label: "Day", get: (r) => day(r.pickup_date), cell: (r) => <>{day(r.pickup_date)}<small>{r.slot_start && `${r.slot_start.slice(0, 5)} to ${r.slot_end?.slice(0, 5) ?? ""}`}</small></> }, { key: "account", label: "Courier" }, { key: "warehouse", label: "Warehouse" }, { key: "shipments", label: "Shipments", num: true }, { key: "expected_packages", label: "Boxes", num: true }, { key: "provider_pickup_id", label: "Courier reference" }, chipCol(), { key: "created_at", label: "Asked", get: (r) => time(r.created_at) }]} empty={<Empty title="No pickups yet" />} /> },
      { id: "manifests", label: "Manifests", body: () => <DataTable screen="manifests" endpoint="manifests" filters={[{ key: "status", label: "Status", options: opts("open closed handed_over") }]} columns={[{ key: "number", label: "Manifest" }, { key: "account", label: "Courier" }, { key: "warehouse", label: "Warehouse" }, { key: "shipment_count", label: "Shipments", num: true }, chipCol(), { key: "receiver_name", label: "Taken by" }, { key: "handed_over_at", label: "Handed over", get: (r) => time(r.handed_over_at) }, { key: "do", label: "", get: () => "", cell: (r) => <span className="actions">{r.document && <a className="btn small" href={r.document.url} target="_blank" rel="noreferrer">Print</a>}{w && r.status === "open" && <Act small run={() => api(`manifests/${r.id}/close`, "POST", {})} done="The manifest is closed and ready to print">Close</Act>}{w && r.status === "closed" && <Button small onClick={() => form({ title: "Hand over", fields: [{ name: "receiver_name", label: "Name of the pickup person", required: true }], button: "Handed over", submit: (v) => api(`manifests/${r.id}/hand-over`, "POST", v), done: "Saved" })}>Hand over</Button>}</span> }]} empty={<Empty title="No manifests yet" />} /> }]} /></>;
}

export function Tracking() {
  const url = useUrl(); const awb = url.get("awb"); const [q, set] = useState(awb);
  const t = useGet(awb ? `tracking/${encodeURIComponent(awb)}` : null);
  return <><Head title="Tracking" sub="Look up an AWB of your shipments." />
    <form className="actions" style={{ marginBottom: 16 }} onSubmit={(e) => { e.preventDefault(); url.set({ awb: q.trim() }); }}><input aria-label="AWB" placeholder="AWB number" value={q} onChange={(e) => set(e.target.value)} style={{ width: 320 }} /><Button kind="main" type="submit">Track</Button></form>
    {awb && (t.error?.status === 404 ? <Empty title="No shipment has this AWB" /> : <Load of={t as Loaded<Row>}>{(d) => <div className="grid2"><Card title={<>{d.courier_name} <TestTag on={d.is_test} /></>}><p style={{ marginBottom: 12 }}><Chip s={d.status} /></p><KV items={[["AWB", <Mono key="a">{d.awb_number}</Mono>], ["Shipment", <Link key="s" href={`/shipments?id=${d.shipment_id}`}>{d.shipment_number}</Link>], ["Order", d.order_number], ["Expected", day(d.promised_delivery_on)], ["Last checked", time(d.last_checked_at)]]} /><p style={{ marginTop: 12 }} className="actions"><a className="btn small" href={d.tracking_url} target="_blank" rel="noreferrer">Buyer page</a>{!d.is_test && <Act small run={() => api(`shipments/${d.shipment_id}/refresh-tracking`, "POST", {})} done="Checked">Check now</Act>}</p></Card>
      <Card title="Scans">{d.events.length ? <ul className="line">{d.events.map((e: Row, i: number) => <li key={i}><b>{label(e.canonical_status)}</b><div>{[e.provider_status, e.location, e.remarks].filter(Boolean).join(", ")}</div><small>{time(e.occurred_at)}</small></li>)}</ul> : <p className="muted">No scan yet.</p>}</Card></div>}</Load>)}
    {!awb && <DataTable screen="moving" views={false} endpoint="shipments" fixed={{ status: "picked_up,in_transit,out_for_delivery,ndr,rto_initiated,rto_in_transit" }} columns={[{ key: "awb", label: "AWB", get: (r) => r.awb_numbers.join(" "), cell: (r) => <Link className="mono" href={`/tracking?awb=${r.awb_numbers[0]}`}>{r.awb_numbers[0]}</Link> }, { key: "courier_name", label: "Courier" }, { key: "order_number", label: "Order" }, chipCol(), { key: "promised_delivery_on", label: "Expected", get: (r) => day(r.promised_delivery_on) }, { key: "last_tracked_at", label: "Last checked", get: (r) => time(r.last_tracked_at) }]} empty={<Empty title="No parcel is on the way" />} />}
  </>;
}
