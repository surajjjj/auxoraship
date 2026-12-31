"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { Suspense, useEffect, useState, type ReactNode } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { setZone, time } from "@/lib/format";
import { MeContext, type Me } from "@/lib/me";
import { Button, Chip, Dialogs, Note, Skeleton, form, open, Modal, toast } from "./kit";
import { Logo } from "./logo";

/** [address, name, permission]. With several permissions, one is enough. */
const NAV: [string, [string, string, string][]][] = [
  ["", [["/overview", "Overview", "orders:read"]]],
  ["Ship", [["/orders", "Orders", "orders:read"], ["/shipments", "Shipments", "shipments:read"], ["/pickups", "Pickups and manifests", "shipments:read"], ["/couriers", "Compare couriers", "rates:read"], ["/tracking", "Tracking", "tracking:read"], ["/pack", "Pack station", "shipments:write"]]],
  ["Resolve", [["/ndr", "NDR", "ndr:read"], ["/rto", "RTO", "ndr:read"], ["/returns", "Returns", "returns:read"]]],
  ["Stock", [["/warehouse", "Warehouse", "inventory:read"], ["/inventory", "Inventory", "inventory:read"]]],
  ["Money", [["/wallet", "Wallet", "finance:read"], ["/cod", "COD", "finance:read"], ["/finance", "Finance", "finance:read"], ["/invoices", "Invoices", "finance:read"], ["/reconciliation", "Reconciliation", "finance:read"]]],
  ["Improve", [["/automation", "Automation", "automation:read"], ["/reports", "Reports", "analytics:read"], ["/insights", "AI analytics", "analytics:read"]]],
  ["Set up", [["/imports", "File imports", ""], ["/team", "Team", "admin:read"], ["/permissions", "Permissions", "admin:read"], ["/settings", "Settings", "admin:read integrations:read webhooks:read"]]],
];

export function Shell({ children }: { children: ReactNode }) {
  const me = useGet<Me>("me", 60000);
  const path = usePathname();
  const [menu, setMenu] = useState(false);
  useEffect(() => setMenu(false), [path]); // eslint-disable-line react-hooks/set-state-in-effect
  if (me.data) setZone(me.data.company.timezone);
  if (!me.data) return <div className="auth">{me.error && me.error.status !== 401 ? <div><Note t="bad">{me.error.message}</Note><p className="under"><Button onClick={me.reload}>Try again</Button> <Button onClick={signOut}>Sign out</Button></p></div> : <div><Skeleton /></div>}</div>;
  const can = (s: string) => !s || s.split(" ").some((x) => me.data!.scopes.includes(x));
  return <MeContext.Provider value={me.data}>
    <div className="shell">
      <nav className={`side ${menu ? "open" : ""}`} aria-label="Main">
        <Logo />
        {NAV.map(([group, items]) => { const l = items.filter((i) => can(i[2]) && (i[0] !== "/wallet" || me.data!.wallet_on)); return l.length > 0 && <section key={group}>{group && <b>{group}</b>}{l.map(([href, name]) => <Link key={href} href={href} aria-current={path === href ? "page" : undefined}>{name}</Link>)}</section>; })}
        {me.data.user.is_platform_admin && <section><b>Auxoraship</b><Link href="/platform" aria-current={path === "/platform" ? "page" : undefined}>Platform</Link></section>}
      </nav>
      {menu && <div className="shade" onClick={() => setMenu(false)} />}
      <div>
        <div className="top">
          <Button className="burger" aria-label="Menu" onClick={() => setMenu(true)}>☰</Button>
          <Find can={can} />
          <span className="grow" />
          <Bell n={me.data.unread} />
          <Account me={me.data} />
        </div>
        <main className="page"><Suspense fallback={<Skeleton rows={8} />}>{children}</Suspense></main>
      </div>
    </div>
    <Dialogs />
  </MeContext.Provider>;
}

const signOut = async () => { try { await api("/panel/logout", "POST", {}); } finally { location.assign("/login"); } };

function Find({ can }: { can: (s: string) => boolean }) {
  const [q, set] = useState("");
  const [term, setTerm] = useState("");
  useEffect(() => { const t = setTimeout(() => setTerm(q.trim()), 250); return () => clearTimeout(t); }, [q]);
  const on = term.length >= 3;
  const e = encodeURIComponent(term);
  const orders = useGet(on && can("orders:read") ? `orders?q=${e}&limit=5` : null);
  const ships = useGet(on && can("shipments:read") ? `shipments?q=${e}&limit=5` : null);
  const close = () => { set(""); setTerm(""); };
  return <div className="find"><input type="search" aria-label="Search" placeholder="Find an order, AWB, phone or name" value={q} onChange={(x) => set(x.target.value)} onKeyDown={(x) => x.key === "Escape" && close()} />
    {on && <div className="find-list">
      {ships.data?.data.map((s: Row) => <Link key={s.id} href={`/shipments?id=${s.id}`} onClick={close}><b>{s.number}</b><span className="mono">{s.awb_numbers[0] ?? ""}</span><Chip s={s.status} /></Link>)}
      {orders.data?.data.map((o: Row) => <Link key={o.id} href={`/orders?id=${o.id}`} onClick={close}><b>{o.order_number}</b><span>{o.shipping_address?.name}</span><Chip s={o.status} /></Link>)}
      {!orders.loading && !ships.loading && !orders.data?.data.length && !ships.data?.data.length && <div className="muted" style={{ padding: 8 }}>Nothing found for “{term}”.</div>}
      {(orders.loading || ships.loading) && !orders.data && <div className="muted" style={{ padding: 8 }}>Searching…</div>}
    </div>}
  </div>;
}

function Bell({ n }: { n: number }) {
  return <Button aria-label={`${n} new messages`} onClick={() => open((close) => <Modal title="Messages" onClose={close}><Messages close={close} /></Modal>)}>Messages{n > 0 && <span className="chip bad">{n}</span>}</Button>;
}
function Messages({ close }: { close: () => void }) {
  const m = useGet("notifications");
  useEffect(() => { api("notifications/read", "POST", {}, true).catch(() => {}); }, []);
  if (!m.data) return <Skeleton />;
  return m.data.data.length ? <ul className="line">{m.data.data.map((x: Row) => <li key={x.id}>{x.link ? <Link href={x.link} onClick={close}>{x.body}</Link> : x.body}<small>{time(x.created_at)}</small></li>)}</ul> : <p className="muted">There is nothing new.</p>;
}

function Account({ me }: { me: Me }) {
  return <details className="menu"><summary className="btn plain"><span className="who">{me.company.name}</span> ▾</summary><div>
    <b>{me.user.full_name}</b><span className="muted">{me.user.email}</span><hr />
    <Link href="/companies">Change company</Link>
    <button onClick={() => form({ title: "New company", fields: [{ name: "new_name", label: "Company name", required: true }], button: "Create", submit: (v) => api("/panel/companies/switch", "POST", v), done: () => location.assign("/overview") })}>New company</button>
    <Link href="/security">Password and two-step sign-in</Link><hr />
    <button onClick={() => signOut().catch((e) => toast(e.message, "bad"))}>Sign out</button>
  </div></details>;
}
