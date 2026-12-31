"use client";

import Link from "next/link";
import { useGet, type Row } from "@/lib/api";
import { day, money, num, pct, today } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Card, Empty, Head, Load, Note, useUrl } from "@/ui/kit";
import { DayLines, Spark } from "@/ui/chart";
import { Icon } from "@/ui/icons";

type Todo = { n: number; name: string; why: string; href: string; icon: string; t?: "bad" | "warn" };
/** The most urgent work first. Lines without work are left out. */
const todo = (d: Row): Todo[] => [
  { n: d.shipments.unknown, name: "Bookings without a clear answer", why: "Check before you book again", href: "/shipments?status=booking_unknown", icon: "ndr", t: "bad" as const },
  { n: d.shipments.failed, name: "Bookings that failed", why: "See the reason and try again", href: "/shipments?status=booking_failed", icon: "ndr", t: "bad" as const },
  { n: d.ndr.open, name: "Not delivered (NDR)", why: d.ndr.late > 0 ? `${d.ndr.late} past the time limit` : "Tell the courier what to do", href: "/ndr?status=open", icon: "clock", t: "warn" as const },
  { n: d.orders.fix, name: "Orders to correct", why: "An address or a product is not right", href: "/orders?status=new", icon: "fix", t: "warn" as const },
  { n: d.exceptions, name: "Parcels to check", why: "Late, stuck or without scans", href: "/shipments?exceptions=1", icon: "pin", t: "warn" as const },
  { n: d.orders.ready, name: "Orders ready to ship", why: "Choose a courier and book", href: "/orders?status=ready", icon: "shipments" },
  { n: d.shipments.to_pick, name: "Waiting for pickup", why: "Labels, manifest and pickup", href: "/shipments?status=booked,pickup_scheduled", icon: "pickups" },
  { n: d.orders.hold, name: "Orders on hold", why: "Release them when they are clear", href: "/orders?status=on_hold", icon: "hold" },
].filter((x) => x.n > 0);

export function Overview() {
  const url = useUrl(); const me = useMe();
  const days = url.get("days") || "30";
  const o = useGet(`overview?days=${days}`, 60000);
  return <>
    <Head title={`Hello, ${String(me.user.full_name ?? "").split(" ")[0] || me.company.name}`} sub={`${me.company.name}, ${day(today())}`}><div className="seg" role="group" aria-label="Period">{["7", "30", "90"].map((d) => <button key={d} aria-pressed={d === days} onClick={() => url.set({ days: d })}>{d} days</button>)}</div></Head>
    <Load of={o} rows={10}>{(d) => { const list = todo(d); const urgent = list.filter((x) => x.t).reduce((a, x) => a + Number(x.n), 0); const of = (k: string) => d.series.map((r: Row) => Number(r[k])); const ended = Number(d.shipments.delivered) + Number(d.shipments.rto);
      return <>
      <section className="belt"><div className="belt-top"><strong>{d.orders.ready > 0 ? `${num(d.orders.ready)} ${Number(d.orders.ready) === 1 ? "order is" : "orders are"} ready to ship` : urgent > 0 ? `${num(urgent)} ${urgent === 1 ? "thing needs" : "things need"} an answer` : "Nothing is waiting on the line"}</strong>
        <p>{d.orders.ready > 0 && urgent > 0 ? `${num(urgent)} other ${urgent === 1 ? "thing needs" : "things need"} your answer.` : "Every parcel on its way from your shelf to the buyer."}</p>
        <div className="actions">{d.orders.ready > 0 && me.can("shipments:write") && <Link className="btn hot" href="/orders?status=ready">Ship them now</Link>}<Link className="btn glass" href="/tracking">Track a parcel</Link></div></div>
        <ol>{([["Ready", d.orders.ready, "/orders?status=ready"], ["For pickup", d.shipments.to_pick, "/shipments?status=booked,pickup_scheduled"], ["On the way", d.shipments.moving, "/shipments?status=picked_up,in_transit"], ["Not delivered", d.ndr.open, "/ndr?status=open"], [`Delivered in ${d.days} days`, d.shipments.delivered, "/shipments?status=delivered"]] as [string, number, string][]).map(([n, v, h]) => <li key={n}><Link href={h}><b>{num(v)}</b><span>{n}</span></Link></li>)}</ol></section>
      <Setup s={d.setup} />
      {d.setup.broken > 0 && <Note t="bad">{d.setup.broken} connection stopped working. <Link href="/settings?tab=connections">See what is wrong</Link></Note>}
      <div className="kpis">
        <Link className="kpi" href="/orders"><span>Orders</span><strong>{num(d.orders.placed)}</strong><small>{money(d.orders.sales)} in sales</small><Spark values={of("orders")} /></Link>
        <Link className="kpi" href="/shipments"><span>Shipped</span><strong>{num(d.shipments.shipped)}</strong><small>{money(d.freight_minor)} freight as quoted</small><Spark values={of("shipped")} color="#f2541b" /></Link>
        <Link className="kpi" href="/rto"><span>Delivered, not returned</span><strong>{ended ? pct(Math.round((d.shipments.delivered / ended) * 1000) / 1000) : "–"}</strong><small>{num(d.shipments.delivered)} delivered, {num(d.shipments.rto)} RTO</small>{ended > 0 && <div className="meter"><span style={{ width: `${(d.shipments.delivered / ended) * 100}%` }} /></div>}</Link>
        <Link className="kpi" href="/cod"><span>COD to come</span><strong>{money(d.cod.due)}</strong><small>from {num(d.cod.n)} delivered parcels, all time</small></Link>
      </div>
      <div className="over">
        <Card title="Orders, shipped and delivered">{d.series.some((r: Row) => r.orders || r.shipped || r.delivered) ? <DayLines rows={d.series} series={[{ key: "orders", name: "Orders", color: "#93abae" }, { key: "shipped", name: "Shipped", color: "#f2541b" }, { key: "delivered", name: "Delivered", color: "#0c6470", fill: true }]} /> : <Empty title="No orders in this period" />}{d.setup.test_couriers > 0 && <p className="muted" style={{ marginTop: 8 }}>Test shipments are not counted.</p>}</Card>
        <Card title="To do now">{list.length ? <ul className="todo">{list.map((x) => <li key={x.name} className={x.t}><Link href={x.href}><span className="ico" style={{ flex: "none" }}><Icon n={x.icon} size={20} /></span><span>{x.name}<small>{x.why}</small></span><b>{num(x.n)}</b></Link></li>)}</ul> : <Empty title="All clear"><p>Nothing waits for you right now.</p></Empty>}</Card>
      </div>
      <Card title={`Couriers in the last ${d.days} days`}>{d.couriers.length ? <div className="scroll"><table><thead><tr><th>Courier</th><th className="num">Shipped</th><th className="num">Delivered</th><th className="num">RTO</th><th className="num">NDR</th><th className="num">Days to deliver</th><th style={{ width: "24%" }}>Delivery rate</th></tr></thead><tbody>{d.couriers.map((c: Row) => <tr key={c.courier}><td><b style={{ fontWeight: 650 }}>{c.courier}</b></td><td className="num">{num(c.shipped)}</td><td className="num">{num(c.delivered)}</td><td className="num">{num(c.rto)}</td><td className="num">{num(c.ndr)}</td><td className="num">{num(c.days)}</td><td><span style={{ display: "flex", gap: 12, alignItems: "center" }}><span className="meter grow"><span style={{ width: `${Number(c.delivery_rate ?? 0) * 100}%` }} /></span><b style={{ fontWeight: 650, minWidth: 46, textAlign: "right" }}>{pct(c.delivery_rate)}</b></span></td></tr>)}</tbody></table></div> : <p className="muted">This fills up after the first real shipments.</p>}</Card>
    </>; }}</Load>
  </>;
}

function Setup({ s }: { s: Row }) {
  const steps: [boolean, string, string, string][] = [[s.warehouses > 0, "Add your warehouse", "/warehouse", "Add"], [s.stores > 0 || s.orders > 0, "Connect your store, or add orders by hand or file", "/settings?tab=connections", "Connect"], [s.couriers > 0, s.test_couriers > 0 ? "Connect a real courier (the test courier is on)" : "Connect a courier", "/settings?tab=connections", "Connect"]];
  if (steps.every((x) => x[0])) return null;
  return <Card title="Get ready to ship" actions={<span className="muted">{steps.filter((x) => x[0]).length} of {steps.length} done</span>}><ol className="steps">{steps.map(([ok, t, href, b], i) => <li key={t} className={ok ? "done" : ""}><span>{ok ? "✓" : i + 1}</span><span className="grow">{t}</span>{!ok && <Link className="btn small" href={href}>{b}</Link>}</li>)}</ol></Card>;
}
