"use client";

import Link from "next/link";
import { useGet } from "@/lib/api";
import { Logo } from "@/ui/logo";
import css from "./landing.module.css";

const BARS = [3, 1, 2, 1, 1, 3, 2, 1, 1, 2, 3, 1, 2, 2, 1, 3, 1, 1, 2, 1, 3, 2, 1, 2, 1, 1, 3, 1, 2, 1];

/** A parcel with its label. Light comes from the left. */
function Parcel() {
  let x = 0;
  return <svg viewBox="0 0 620 520" className={css.parcel} role="img" aria-label="A cardboard parcel with a shipping label">
    <defs><linearGradient id="front" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stopColor="#dcaa6e" /><stop offset="1" stopColor="#c98f50" /></linearGradient><linearGradient id="top" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stopColor="#f0cb98" /><stop offset="1" stopColor="#e2b57c" /></linearGradient></defs>
    <path d="M40 470 L450 470 L612 392 L612 420 L470 508 L60 508Z" fill="#14226b" opacity=".45" />
    <path d="M30 150 L196 62 L604 62 L450 150Z" fill="url(#top)" /><path d="M450 150 L604 62 L604 382 L450 484Z" fill="#a36f38" /><path d="M30 150H450V484H30Z" fill="url(#front)" />
    <path d="M30 150H450" stroke="#f7dcb4" strokeWidth="3" />
    <path d="M206 150 L364 62 H424 L270 150Z" fill="#f8e6c8" opacity=".75" /><path d="M206 150H270V212L259 206L248 213L238 206L227 213L217 206L206 212Z" fill="#f8e6c8" opacity=".8" />
    <path d="M478 330 l22 -14 v52 l-22 14z M512 308 l22 -14 v52 l-22 14z" fill="#7d5226" /><path d="M474 326 l15 -26 l15 6z M508 304 l15 -26 l15 6z" fill="#7d5226" />
    <g transform="translate(76 226)"><rect x="5" y="7" width="270" height="226" rx="4" fill="#8d5e2c" opacity=".5" /><rect width="270" height="226" rx="4" fill="#fff" />
      <path d="M16 34L27 14l11 20-11-5z" fill="#2342c0" /><text x="46" y="31" fontSize="17" fontWeight="600" fill="#152033">Auxoraship</text><rect x="196" y="14" width="58" height="24" rx="3" fill="#152033" /><text x="225" y="31" fontSize="14" fontWeight="600" fill="#fff" textAnchor="middle">COD</text>
      <path d="M0 50H270M0 128H270M150 50V128" stroke="#152033" strokeWidth="1.5" />
      <text x="16" y="70" fontSize="12" fill="#566176">Deliver to</text><text x="16" y="91" fontSize="16" fontWeight="600" fill="#152033">Mumbai</text><text x="16" y="112" fontSize="14" fill="#152033">Maharashtra</text>
      <text x="164" y="70" fontSize="12" fill="#566176">PIN</text><text x="164" y="104" fontSize="27" fontWeight="600" fill="#152033">400050</text>
      <g transform="translate(16 142)">{BARS.map((w, i) => { const at = x; x += w * 2.6 + 3; return <rect key={i} x={at} width={w * 2.6} height="52" fill="#152033" />; })}</g>
      <text x="135" y="214" fontSize="13" fill="#152033" textAnchor="middle" className="mono">AWB on every parcel</text></g>
  </svg>;
}

const STEPS = [["Order comes in", "Orders from your stores land in one list. Addresses, stock and cash orders are checked before anything ships."], ["Courier is chosen", "Prices, speed and past deliveries sit side by side. Your rules pick, or you do."], ["Parcel goes out", "Labels, manifests and pickups for one order or a few hundred at once."], ["Buyer is kept informed", "A tracking page and messages by email, SMS and WhatsApp. A failed delivery gets an answer from the buyer."], ["Money is matched", "COD payments, freight bills and weight differences are compared with every parcel."]];
const WORKS = [["Stores", "Shopify, WooCommerce, Magento, BigCommerce, PrestaShop, Wix, OpenCart, Amazon, Flipkart"], ["Couriers in India", "Delhivery, Ekart, Shadowfax, Amazon Shipping"], ["Couriers abroad", "FedEx, DHL Express, Aramex"], ["Your own systems", "API, webhooks, files and an integration builder"]];

export function Landing() {
  const conf = useGet("/panel/config"); const open = conf.data?.signup_enabled;
  return <div className={css.page}>
    <header className={css.hero}><nav className={css.nav}><Logo href="/" /><span><a href="#how">How it works</a><a href="#connects">Connections</a></span><Link className={css.signin} href="/login">Sign in</Link></nav>
      <div className={css.first}><div><h1>All your orders and couriers in one panel</h1><p>Auxoraship brings your stores and your own courier accounts together, from the first order to the last rupee of COD.</p>
        <p className={css.go}><Link className={css.main} href="/login">Open the panel</Link>{open && <Link className={css.second} href="/register">Create a company account</Link>}</p></div><Parcel /></div></header>
    <section className={css.band} id="how"><h2>What happens to an order</h2><ol className={css.steps}>{STEPS.map(([t, d]) => <li key={t}><h3>{t}</h3><p>{d}</p></li>)}</ol></section>
    <section className={css.shot}><div><h2>The day at a glance</h2><p>What is late, what waits for you and what each courier delivers.</p></div>
      {/* eslint-disable-next-line @next/next/no-img-element */}
      <figure><img src="/panel.webp" width={1440} height={900} alt="The overview screen of the Auxoraship panel" loading="lazy" /><figcaption>Sample data</figcaption></figure></section>
    <section className={css.band} id="connects"><h2>Works with what you already use</h2><dl className={css.works}>{WORKS.map(([t, d]) => <div key={t}><dt>{t}</dt><dd>{d}</dd></div>)}</dl><p className={css.fine}>You connect your own accounts. Prices and COD money stay between you and your courier.</p></section>
    <section className={css.end}><h2>Your parcels are waiting</h2><Link className={css.main} href="/login">Open the panel</Link></section>
    <footer className={css.foot}><span>Auxoraship</span><span><Link href="/login">Sign in</Link></span></footer>
  </div>;
}
