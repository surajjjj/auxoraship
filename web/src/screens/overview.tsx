"use client";

import Link from "next/link";
import { useGet, type Row } from "@/lib/api";
import { money, num, pct } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Button, Card, Empty, Head, Load, Note, useUrl } from "@/ui/kit";
import { DayLines } from "@/ui/chart";

const Stat = ({ name, value, sub, href }: { name: string; value: string; sub?: string; href: string }) => <Link href={href}><span>{name}</span><strong>{value}</strong>{sub && <small>{sub}</small>}</Link>;

export function Overview() {
  const url = useUrl(); const me = useMe();
  const days = url.get("days") || "30";
  const o = useGet(`overview?days=${days}`, 60000);
  return <>
    <Head title="Overview" sub={me.company.name}><select aria-label="Period" value={days} onChange={(e) => url.set({ days: e.target.value })}>{["7", "30", "90"].map((d) => <option key={d} value={d}>Last {d} days</option>)}</select></Head>
    <Load of={o} rows={10}>{(d) => <>
      <Setup s={d.setup} />
      {d.setup.broken > 0 && <Note t="bad">{d.setup.broken} connection stopped working. <Link href="/integrations?status=error">See what is wrong</Link></Note>}
      {d.shipments.unknown > 0 && <Note t="warn">{d.shipments.unknown} booking has no clear answer from the courier. <Link href="/shipments?status=booking_unknown">Check before you book again</Link></Note>}
      <h2 style={{ margin: "4px 0 8px" }}>To do now</h2>
      <div className="stats">
        <Stat name="Ready to ship" value={num(d.orders.ready)} href="/orders?status=ready" />
        <Stat name="Orders to correct" value={num(d.orders.fix)} href="/orders?status=new" />
        <Stat name="On hold" value={num(d.orders.hold)} href="/orders?status=on_hold" />
        <Stat name="Waiting for pickup" value={num(d.shipments.to_pick)} href="/shipments?status=booked" />
        <Stat name="Booking failed" value={num(d.shipments.failed)} href="/shipments?status=booking_failed" />
        <Stat name="Not delivered (NDR)" value={num(d.ndr.open)} sub={d.ndr.late > 0 ? `${d.ndr.late} past the time limit` : undefined} href="/ndr?status=open" />
        <Stat name="Parcels to check" value={num(d.exceptions)} href="/shipments?exceptions=1" />
      </div>
      <h2 style={{ margin: "4px 0 8px" }}>Last {d.days} days</h2>
      <div className="stats">
        <Stat name="Orders" value={num(d.orders.placed)} sub={money(d.orders.sales)} href="/orders" />
        <Stat name="Shipped" value={num(d.shipments.shipped)} href="/shipments" />
        <Stat name="Delivered" value={num(d.shipments.delivered)} href="/shipments?status=delivered" />
        <Stat name="RTO" value={num(d.shipments.rto)} href="/rto" />
        <Stat name="Shipping cost" value={money(d.freight_minor)} sub="as quoted at booking" href="/finance" />
        <Stat name="COD to come" value={money(d.cod.due)} sub={`${num(d.cod.n)} parcels, all time`} href="/cod" />
      </div>
      <Card title="Orders, shipped and delivered">{d.series.some((r: Row) => r.orders || r.shipped || r.delivered) ? <DayLines rows={d.series} series={[{ key: "orders", name: "Orders", color: "#257de0" }, { key: "shipped", name: "Shipped", color: "#f47230" }, { key: "delivered", name: "Delivered", color: "#00b894" }]} /> : <Empty title="No orders in this period" />}{d.setup.test_couriers > 0 && <p className="muted" style={{ marginTop: 8 }}>Test shipments are not counted.</p>}</Card>
      <Card title="Couriers">{d.couriers.length ? <div className="scroll"><table><thead><tr><th>Courier</th><th className="num">Shipped</th><th className="num">Delivered</th><th className="num">RTO</th><th className="num">NDR</th><th className="num">Days to deliver</th><th className="num">Delivery rate</th></tr></thead><tbody>{d.couriers.map((c: Row) => <tr key={c.courier}><td>{c.courier}</td><td className="num">{num(c.shipped)}</td><td className="num">{num(c.delivered)}</td><td className="num">{num(c.rto)}</td><td className="num">{num(c.ndr)}</td><td className="num">{num(c.days)}</td><td className="num">{pct(c.delivery_rate)}</td></tr>)}</tbody></table></div> : <p className="muted">This fills up after the first real shipments.</p>}</Card>
    </>}</Load>
  </>;
}

function Setup({ s }: { s: Row }) {
  const steps: [boolean, string, string, string][] = [[s.warehouses > 0, "Add your warehouse", "/warehouse", "Add"], [s.stores > 0 || s.orders > 0, "Connect your store, or add orders by hand or file", "/integrations?tab=catalogue&kind=channel", "Connect"], [s.couriers > 0, s.test_couriers > 0 ? "Connect a real courier (the test courier is on)" : "Connect a courier", "/integrations?tab=catalogue&kind=courier", "Connect"]];
  if (steps.every((x) => x[0])) return null;
  return <Card title="Get ready to ship"><ol className="steps">{steps.map(([ok, t, href, b], i) => <li key={t} className={ok ? "done" : ""}><span>{ok ? "✓" : i + 1}</span><span className="grow">{t}</span>{!ok && <Link className="btn small" href={href}>{b}</Link>}</li>)}</ol></Card>;
}
export { Button };
