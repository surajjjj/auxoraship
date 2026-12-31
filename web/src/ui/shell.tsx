"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { Suspense, useEffect, useRef, useState, type ReactNode } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { setZone, time } from "@/lib/format";
import { MeContext, type Me } from "@/lib/me";
import { Button, Chip, Dialogs, Face, Note, Skeleton, form, open, Modal, toast } from "./kit";
import { Icon } from "./icons";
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
  return <MeContext.Provider value={me.data}><Frame me={me.data} can={can} path={path} menu={menu} setMenu={setMenu}>{children}</Frame><Dialogs /></MeContext.Provider>;
}

function Frame({ me, can, path, menu, setMenu, children }: { me: Me; can: (s: string) => boolean; path: string; menu: boolean; setMenu: (v: boolean) => void; children: ReactNode }) {
  const [rail, setRail] = useState(false);
  useEffect(() => { try { setRail(localStorage.getItem("ax:rail") === "1"); } catch { /* The browser keeps nothing. */ } }, []); // eslint-disable-line react-hooks/set-state-in-effect
  const orders = useGet<Record<string, number>>(can("orders:read") ? "orders/counts" : null, 60000);
  const ships = useGet<Record<string, number>>(can("shipments:read") ? "shipments/counts" : null, 60000);
  const n: Record<string, number> = { "/orders": orders.data?.ready ?? 0, "/ndr": ships.data?.ndr ?? 0 };
  const at = (href: string) => path === href ? "page" as const : undefined;
  const item = (href: string, name: string) => <Link key={href} href={href} aria-current={at(href)} title={rail ? name : undefined}><Icon n={href.slice(1)} /><span>{name}</span>{n[href] > 0 && <i className={href === "/ndr" ? "hot" : ""}>{n[href]}</i>}</Link>;
  return <>
    <div className={`shell ${rail ? "rail" : ""}`}>
      <nav className={`side ${menu ? "open" : ""}`} aria-label="Main">
        <Logo />
        <div className="side-list">
          {NAV.map(([group, items]) => { const l = items.filter((i) => can(i[2]) && (i[0] !== "/wallet" || me.wallet_on)); return l.length > 0 && <section key={group}>{group && <b>{group}</b>}{l.map(([href, name]) => item(href, name))}</section>; })}
          {me.user.is_platform_admin && <section><b>Auxoraship</b>{item("/platform", "Platform")}</section>}
        </div>
        <div className="side-foot"><button aria-label={rail ? "Show the menu names" : "Make the menu small"} onClick={() => { setRail(!rail); try { localStorage.setItem("ax:rail", rail ? "0" : "1"); } catch { /* The browser keeps nothing. */ } }}><Icon n="rail" /><span>Small menu</span></button></div>
      </nav>
      {menu && <div className="shade" onClick={() => setMenu(false)} />}
      <div>
        <div className="top">
          <Button className="burger round" aria-label="Menu" onClick={() => setMenu(true)}><Icon n="menu" /></Button>
          <Find can={can} />
          <span className="grow" />
          {can("orders:write") && <Link className="btn main add" href="/orders?new=1"><Icon n="plus" size={16} />New order</Link>}
          <Bell n={me.unread} />
          <Account me={me} />
        </div>
        <main className="page"><Suspense fallback={<Skeleton rows={8} />}>{children}</Suspense></main>
      </div>
    </div>
    <nav className="dock" aria-label="Quick">
      {([["/overview", "Home", "orders:read"], ["/orders", "Orders", "orders:read"], ["/shipments", "Shipments", "shipments:read"], ["/ndr", "NDR", "ndr:read"]] as const).filter((x) => can(x[2])).map(([href, name]) => <Link key={href} href={href} aria-current={at(href)}><Icon n={href.slice(1)} size={21} />{name}{n[href] > 0 && <i>{n[href]}</i>}</Link>)}
      <button onClick={() => setMenu(true)}><Icon n="menu" size={21} />More</button>
    </nav>
  </>;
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
  const box = useRef<HTMLInputElement>(null);
  useEffect(() => { const k = (x: KeyboardEvent) => { if ((x.ctrlKey || x.metaKey) && x.key.toLowerCase() === "k") { x.preventDefault(); box.current?.focus(); } }; window.addEventListener("keydown", k); return () => window.removeEventListener("keydown", k); }, []);
  const word = q.trim().toLowerCase();
  const pages = word.length > 1 ? NAV.flatMap((g) => g[1]).filter((i) => can(i[2]) && i[1].toLowerCase().includes(word)).slice(0, 5) : [];
  return <div className="find"><Icon n="search" /><kbd>Ctrl K</kbd><input ref={box} type="search" aria-label="Search" placeholder="Find an order, AWB, phone or page" value={q} onChange={(x) => set(x.target.value)} onKeyDown={(x) => x.key === "Escape" && close()} />
    {(on || pages.length > 0) && <div className="find-list">
      {pages.length > 0 && <><b>Pages</b>{pages.map(([href, name]) => <Link key={href} href={href} onClick={close}><Icon n={href.slice(1)} />{name}</Link>)}</>}
      {!!ships.data?.data.length && <b>Shipments</b>}
      {ships.data?.data.map((s: Row) => <Link key={s.id} href={`/shipments?id=${s.id}`} onClick={close}><b>{s.number}</b><span className="mono">{s.awb_numbers[0] ?? ""}</span><Chip s={s.status} /></Link>)}
      {!!orders.data?.data.length && <b>Orders</b>}
      {orders.data?.data.map((o: Row) => <Link key={o.id} href={`/orders?id=${o.id}`} onClick={close}><b>{o.order_number}</b><span>{o.shipping_address?.name}</span><Chip s={o.status} /></Link>)}
      {on && !pages.length && !orders.loading && !ships.loading && !orders.data?.data.length && !ships.data?.data.length && <div className="muted" style={{ padding: 8 }}>Nothing found for “{term}”.</div>}
      {(orders.loading || ships.loading) && !orders.data && <div className="muted" style={{ padding: 8 }}>Searching…</div>}
    </div>}
  </div>;
}

function Bell({ n }: { n: number }) {
  return <Button className="round" title="Messages" aria-label={`Messages, ${n} new`} onClick={() => open((close) => <Modal title="Messages" onClose={close}><Messages close={close} /></Modal>)}><Icon n="bell" size={20} />{n > 0 && <i>{n}</i>}</Button>;
}
function Messages({ close }: { close: () => void }) {
  const m = useGet("notifications");
  useEffect(() => { api("notifications/read", "POST", {}, true).catch(() => {}); }, []);
  if (!m.data) return <Skeleton />;
  return m.data.data.length ? <ul className="line">{m.data.data.map((x: Row) => <li key={x.id}>{x.link ? <Link href={x.link} onClick={close}>{x.body}</Link> : x.body}<small>{time(x.created_at)}</small></li>)}</ul> : <p className="muted">There is nothing new.</p>;
}

function Account({ me }: { me: Me }) {
  return <details className="menu account"><summary aria-label="Your account"><Face name={me.company.name} /><span className="who"><b>{me.company.name}</b><small>{me.user.full_name}</small></span><Icon n="down" size={16} /></summary><div>
    <b>{me.user.full_name}</b><span className="muted">{me.user.email}</span><hr />
    <Link href="/companies"><Icon n="warehouse" />Change company</Link>
    <button onClick={() => form({ title: "New company", fields: [{ name: "new_name", label: "Company name", required: true }], button: "Create", submit: (v) => api("/panel/companies/switch", "POST", v), done: () => location.assign("/overview") })}><Icon n="plus" />New company</button>
    <Link href="/security"><Icon n="lock" />Password and two-step sign-in</Link><hr />
    <button onClick={() => signOut().catch((e) => toast(e.message, "bad"))}><Icon n="out" />Sign out</button>
  </div></details>;
}
