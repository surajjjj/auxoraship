"use client";
/* eslint-disable @next/next/no-img-element */

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { useGet } from "@/lib/api";
import { Icon } from "@/ui/icons";
import { Logo, Mark } from "@/ui/logo";
import css from "./landing.module.css";

const STEPS = [
  ["The order comes in", "Orders from every store land in one list. Address, phone, pincode and stock are checked first."],
  ["It is packed", "Print labels for one order or a few hundred. A scan tells the packer when a wrong piece goes in."],
  ["It is on the road", "Each courier uses its own words for a scan. You see one clear status for all of them."],
  ["The buyer is home", "The buyer follows a tracking page, and answers there if a delivery fails."],
  ["The money is matched", "COD payments and freight bills are compared with every parcel."],
];

const SCREENS: [string, string, string, string, string[]][] = [
  ["overview", "Overview", "overview", "The day at a glance", ["What is ready, what is late and what waits for your answer", "Orders, shipped and delivered, day by day", "Delivery record of each courier"]],
  ["orders", "Orders", "orders", "Every store in one list", ["Bulk booking, hold, tag, cancel and CSV export", "Incomplete addresses go to a list of their own", "RTO risk of an order, with the reason written next to it"]],
  ["compare", "Compare couriers", "couriers", "Prices next to the record", ["Freight, COD fee and GST shown separately", "Days to deliver and the share that came back", "Your own rules can choose for you"]],
  ["shipment", "Tracking", "tracking", "One status for every courier", ["Every scan with place and time", "Label, invoice, manifest and pickup from the same place", "A link the buyer can open without a login"]],
  ["ndr", "Failed deliveries", "ndr", "Answer before the time limit", ["Every NDR with the reason and the hours left", "Try again, correct the address, or bring it back", "The buyer can answer from the tracking page"]],
  ["cod", "COD", "cod", "Know who owes you what", ["Import the courier's payment file", "Every AWB is matched, short payments stand out", "Overdue amounts for each courier"]],
];

type Pick = "price" | "speed" | "record";
const QUOTES = [
  { name: "Northline", kind: "Surface", price: 72, days: 3, ok: 93 }, { name: "Vayu Express", kind: "Air", price: 99, days: 2, ok: 90 }, { name: "Metro Parcel", kind: "Next day", price: 113, days: 1, ok: 88 }, { name: "Coastline", kind: "Economy", price: 58, days: 5, ok: 86 },
];
const PICKS: [Pick, string, (q: (typeof QUOTES)[0]) => number][] = [["price", "Lowest price", (q) => q.price], ["speed", "Fastest", (q) => q.days], ["record", "Best delivery record", (q) => -q.ok]];

const ALL: [string, string, string[]][] = [
  ["orders", "Orders", ["All stores in one list", "Orders by file, API or by hand", "Address and pincode check", "Split into several shipments", "Hold, release, tag and cancel in bulk"]],
  ["pickups", "Shipping", ["Prices of all your couriers", "Rules that choose the courier", "Bulk booking and labels", "Pickup requests and manifests", "Parcels abroad with customs papers"]],
  ["pack", "Packing", ["Barcode pack station", "Warning for a wrong or missing piece", "Handover scan for the courier", "Works on a phone or a scanner"]],
  ["warehouse", "Warehouse and stock", ["Several warehouses and shelves", "Stock kept for open orders", "Transfers between warehouses", "Suppliers and purchase orders", "Every movement written down"]],
  ["tracking", "Tracking and buyers", ["One status for all couriers", "Tracking page for the buyer", "Email, SMS and WhatsApp messages", "Buyer confirms cash orders by link"]],
  ["ndr", "NDR, RTO and returns", ["Reason and time limit of each NDR", "Reattempt or new address", "Check-in when an RTO arrives", "Returns, exchanges and refunds"]],
  ["cod", "Money", ["COD due from each courier", "Freight bill checked line by line", "Weight differences with photo proof", "GST invoices and credit notes", "A ledger that cannot be rewritten"]],
  ["automation", "Rules and reports", ["If this, then that rules", "Ready ideas to start with", "Reports as CSV", "Ask in plain words, in English or Hindi", "Risk score with its reasons"]],
  ["settings", "Your own systems", ["REST API and webhooks", "File and SFTP import", "Builder for your own connection", "Sign-in for other apps with limited rights"]],
];

const WORKS: [string, string, string[]][] = [
  ["Stores and marketplaces", "Orders come in, the AWB goes back.", ["Shopify", "WooCommerce", "Magento", "BigCommerce", "PrestaShop", "Wix", "OpenCart", "Amazon", "Flipkart"]],
  ["Couriers in India", "Your own account and your own rates.", ["Delhivery", "Ekart", "Shadowfax", "Amazon Shipping"]],
  ["Couriers abroad", "With customs papers.", ["FedEx", "DHL Express", "Aramex"]],
  ["Messages and papers", "Sent from your own accounts.", ["WhatsApp Cloud API", "MSG91 SMS", "Your email server", "ClearTax e-invoice"]],
];

const SAFE: [string, string, string][] = [
  ["team", "Your company is kept apart", "The database itself refuses to show one company the rows of another."],
  ["permissions", "Two-step sign-in", "A code from your phone, with recovery codes for the day you lose it."],
  ["lock", "Keys are stored encrypted", "Courier and store keys are locked before they are saved."],
  ["settings", "Rights for each person", "A packer sees parcels, not money. You decide with ticks."],
  ["reports", "A record of who did what", "The activity log cannot be changed or deleted."],
  ["download", "Backup every night", "An encrypted copy of the data, made every night."],
];

const START = [["Add your warehouse", "The address your parcels leave from."], ["Connect a store", "Sign in at your store, or paste its key once."], ["Connect a courier", "Use the account you already have with the courier."], ["Ship the first order", "Start with the test courier, then switch to the real one."]];

const ASK = [
  ["Do I need my own courier account?", "Yes. Auxoraship works with the accounts and rates you have with each courier. Your COD money goes from the courier to you, not through us."],
  ["Which couriers can I connect today?", "Delhivery, Ekart, Shadowfax and Amazon Shipping inside India, and FedEx, DHL Express and Aramex abroad. Others follow when they give us the documents of their system."],
  ["What if the courier does not answer during booking?", "The shipment waits for a check. It is marked as booked only after the courier has sent an AWB, and it is never booked a second time by itself, so you do not pay twice."],
  ["Can I try it without shipping anything?", "Yes. A test courier is built in. Its parcels carry a TEST mark and stay out of your money and reports."],
  ["Does the panel work on a phone?", "Yes, in the browser of the phone. There is nothing to install."],
  ["Does the AI cancel or book orders?", "No. Risk scores and answers only advise. A rule or a person decides."],
  ["Can my developer connect our own software?", "Yes, with the API, webhooks, file import or the integration builder. The API description is part of the product."],
];

/** The demo film, with the same pictures in two languages. */
function Film() {
  const [lang, setLang] = useState<"hi" | "en">("hi"); const [on, setOn] = useState(false); const v = useRef<HTMLVideoElement>(null); const at = useRef(0);
  const change = (l: "hi" | "en") => { if (l === lang) return; at.current = v.current ? v.current.currentTime / (v.current.duration || 1) : 0; setLang(l); };
  return <section className={css.film} id="film"><div className={css.filmHead}><div><h2>See it work, start to finish</h2><p>A short tour of the real panel, with sample data.</p></div>
    <div className={css.langs} role="group" aria-label="Language of the film"><button aria-pressed={lang === "hi"} onClick={() => change("hi")} lang="hi">हिन्दी</button><button aria-pressed={lang === "en"} onClick={() => change("en")}>English</button></div></div>
    <div className={css.screen}><video key={lang} ref={v} src={`/film/${lang}.mp4`} poster="/film/poster.webp" controls={on} playsInline preload="none" autoPlay={on} onPlay={() => setOn(true)} onLoadedMetadata={(e) => { if (at.current > 0) e.currentTarget.currentTime = at.current * e.currentTarget.duration; at.current = 0; }}><track kind="captions" src={`/film/${lang}.vtt`} srcLang={lang} label={lang === "hi" ? "हिन्दी" : "English"} /></video>
      {!on && <button className={css.play} onClick={() => { setOn(true); void v.current?.play(); }}><span aria-hidden><svg width="30" height="30" viewBox="0 0 30 30"><path d="M9 5.500v19l16-9.500z" fill="currentColor" /></svg></span>{lang === "hi" ? "फ़िल्म चलाएँ" : "Play the film"}</button>}</div></section>;
}

/** Try the courier choice. The order of the list follows what matters to the seller. */
function Chooser() {
  const [p, set] = useState<Pick>("price"); const by = PICKS.find((x) => x[0] === p)![2]; const order = [...QUOTES].sort((a, b) => by(a) - by(b));
  return <div className={css.chooser}><div className={css.pickBar} role="group" aria-label="Choose by">{PICKS.map(([k, t]) => <button key={k} aria-pressed={p === k} onClick={() => set(k)}>{t}</button>)}</div>
    <div className={css.quotes}>{QUOTES.map((q) => { const i = order.indexOf(q); return <div key={q.name} className={i ? "" : css.best} style={{ transform: `translateY(${i * 82}px)` }}><span className={css.co}>{q.name}<small>{q.kind}</small></span><span><b>₹{q.price}</b><small>with GST</small></span><span><b>{q.days} {q.days > 1 ? "days" : "day"}</b><small>to deliver</small></span><span><b>{q.ok}%</b><small>delivered</small></span></div>; })}</div>
    <p className={css.note}>Sample couriers and prices.</p></div>;
}

function Tour() {
  const [i, set] = useState(0); const [id, , , title, points] = SCREENS[i];
  return <section className={css.tour} id="panel"><h2>Look inside the panel</h2>
    <div className={css.tabs} role="tablist" aria-label="Screens">{SCREENS.map(([k, n, icon], x) => <button key={k} role="tab" aria-selected={i === x} onClick={() => set(x)}><Icon n={icon} />{n}</button>)}</div>
    <div className={css.look} role="tabpanel"><div><h3>{title}</h3><ul>{points.map((x) => <li key={x}><Icon n="check" size={17} />{x}</li>)}</ul></div>
      <figure><img key={id} src={`/screens/${id}.webp`} width={1600} height={1000} alt={`The ${SCREENS[i][1]} screen of the panel`} /><figcaption>Real screen, sample data</figcaption></figure></div></section>;
}

export function Landing() {
  const conf = useGet("/panel/config"); const open = conf.data?.signup_enabled; const [menu, setMenu] = useState(false); const [solid, setSolid] = useState(false);
  useEffect(() => { const f = () => setSolid(scrollY > 40); f(); addEventListener("scroll", f, { passive: true }); return () => removeEventListener("scroll", f); }, []);
  const cta = <>{open ? <><Link className={css.main} href="/register">Create a company account</Link><Link className={css.second} href="/login">Sign in</Link></> : <Link className={css.main} href="/login">Open the panel</Link>}</>;
  return <div className={css.page}>
    <header className={`${css.nav} ${solid || menu ? css.solid : ""}`}><Logo href="/" /><nav className={menu ? css.openMenu : ""} aria-label="Page" onClick={() => setMenu(false)}><a href="#film">Film</a><a href="#how">How it works</a><a href="#panel">Panel</a><a href="#all">Everything in it</a><a href="#connects">Connections</a><a href="#questions">Questions</a></nav>
      <Link className={css.signin} href="/login">Sign in</Link><button className={css.burger} aria-label="Menu" aria-expanded={menu} onClick={() => setMenu(!menu)}><Icon n="menu" size={22} /></button></header>

    <section className={css.hero}><div><h1>All your orders and couriers in one panel</h1><p>Auxoraship brings your stores and your own courier accounts together, from the first order to the last rupee of COD.</p><div className={css.go}>{cta}<a className={css.watch} href="#film"><svg width="16" height="16" viewBox="0 0 30 30" aria-hidden><path d="M7 3v24l20-12z" fill="currentColor" /></svg>Watch the film</a></div></div></section>

    <Film />

    <section className={css.road} id="how"><div className={css.wide}><h2>Follow one parcel</h2><p>From your shop to the buyer&apos;s door, and the money back to you.</p></div>
      <div className={css.city} aria-hidden><div className={css.scene}><img src="/art/city.webp" width={2600} height={800} alt="" loading="lazy" /><img className={css.v1} src="/art/van.webp" alt="" /><img className={css.v2} src="/art/truck.webp" alt="" /><img className={css.v3} src="/art/scooter.webp" alt="" /></div></div>
      <ol className={css.steps}>{STEPS.map(([t, d]) => <li key={t}><h3>{t}</h3><p>{d}</p></li>)}</ol></section>

    <Tour />

    <section className={css.choose}><div><h2>The right courier for each order</h2><p>The cheapest courier is not cheap when the parcel comes back. Auxoraship puts price, speed and the delivery record of each courier side by side, and explains its advice in one line.</p><p>Set a rule once, such as &ldquo;COD above ₹2,000 goes with the best record&rdquo;, and it chooses for you.</p></div><Chooser /></section>

    <section className={css.buyer}><div className={css.phone}><img src="/screens/track.webp" width={780} height={1500} alt="The tracking page a buyer sees on the phone" loading="lazy" /></div>
      <div><h2>Your buyer always knows</h2><p>The buyer opens a link and sees the parcel. No app, no login, and never the full address or phone number on the page.</p>
        <dl><div><dt>Before you ship</dt><dd>For a cash order the buyer taps &ldquo;Yes, send it&rdquo; or &ldquo;No, cancel the order&rdquo;. You do not pay for a parcel nobody wants.</dd></div><div><dt>On the way</dt><dd>Messages by email, SMS or WhatsApp, from your own accounts and with your own approved text.</dd></div><div><dt>When a delivery fails</dt><dd>The buyer picks another day, corrects the address or gives a new phone number. You pass it to the courier.</dd></div></dl></div></section>

    <section className={css.all} id="all"><h2>Everything in it</h2><p className={css.lead}>The whole list, so you can check before you start.</p><div className={css.grid}>{ALL.map(([icon, t, l]) => <article key={t}><i><Icon n={icon} size={24} /></i><h3>{t}</h3><ul>{l.map((x) => <li key={x}>{x}</li>)}</ul></article>)}</div></section>

    <section className={css.works} id="connects"><div className={css.worksHead}><h2>Works with what you already use</h2><p>You connect your own accounts. Prices and COD money stay between you and your courier.</p></div>{WORKS.map(([t, d, l]) => <div key={t} className={css.row}><div><h3>{t}</h3><p>{d}</p></div><ul>{l.map((x) => <li key={x}>{x}</li>)}</ul></div>)}<p className={css.fine}>Names belong to their owners. Auxoraship is an independent product and is not run by any of them.</p></section>

    <section className={css.safe}><h2>Built so that mistakes stay small</h2><div>{SAFE.map(([icon, t, d]) => <article key={t}><Icon n={icon} size={24} /><h3>{t}</h3><p>{d}</p></article>)}</div></section>

    <section className={css.start}><h2>Ready in four steps</h2><ol>{START.map(([t, d]) => <li key={t}><h3>{t}</h3><p>{d}</p></li>)}</ol></section>

    <section className={css.ask} id="questions"><h2>Questions</h2><div>{ASK.map(([q, a]) => <details key={q}><summary>{q}</summary><p>{a}</p></details>)}</div></section>

    <section className={css.end}><div><Mark size={52} /><h2>Your parcels are waiting</h2><div className={css.go}>{cta}</div></div></section>
    <footer className={css.foot}><Logo href="/" /><nav aria-label="Footer"><a href="#film">Film</a><a href="#how">How it works</a><a href="#panel">Panel</a><a href="#all">Everything in it</a><a href="#connects">Connections</a><a href="#questions">Questions</a><Link href="/login">Sign in</Link></nav><p>Auxoraship is made by Auxora Systems.</p></footer>
  </div>;
}
