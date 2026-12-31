"use client";

import Link from "next/link";
import { useParams, useSearchParams } from "next/navigation";
import { useState, type ReactNode } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { day, label, money, time } from "@/lib/format";
import { Button, Card, Chip, Face, Form, Load, Note, Stops, TestTag, form, type Field } from "@/ui/kit";
import { Icon } from "@/ui/icons";
import { Logo } from "@/ui/logo";

const PROMISES: [string, string][] = [["automation", "Orders from every store in one list"], ["pickups", "Your own courier accounts, your own prices"], ["wallet", "COD and freight bills matched parcel by parcel"]];
/** The way in: the form on one side, the parcel line on the other. */
const Box = ({ title, sub, children, under }: { title: string; sub?: string; children: ReactNode; under?: ReactNode }) => <div className="door">
  <div className="door-form"><header><Logo href="/" /><Link href="/">Back to the website</Link></header>
    <section><h1>{title}</h1>{sub && <p className="sub">{sub}</p>}{children}{under && <p className="under">{under}</p>}</section>
    <footer><Icon n="permissions" size={16} />Sign-in is encrypted, and you can turn on two-step sign-in in your account.</footer></div>
  <aside className="door-art"><div><h2>Every parcel, from the order to the last rupee of COD</h2><ul>{PROMISES.map(([i, t]) => <li key={t}><Icon n={i} />{t}</li>)}</ul></div></aside>
</div>;
const next = (q: { get: (k: string) => string | null }) => { const n = q.get("next") ?? ""; return n.startsWith("/") && !n.startsWith("//") && !n.startsWith("/\\") ? n : "/overview"; };
const PASSWORD: Field = { name: "password", label: "New password", type: "password", required: true, help: "At least 10 characters, with letters and numbers." };
const go = (r: Row, to: string) => location.assign(r.next === "choose_company" ? "/companies?next=" + encodeURIComponent(to) : to);

export function Login() {
  const q = useSearchParams();
  const conf = useGet("/panel/config");
  const [mfa, setMfa] = useState(false);
  const to = next(q);
  if (mfa) return <Box title="Two-step sign-in" sub="Enter the code from your authenticator app, or one of your recovery codes." under={<Button kind="link" onClick={() => setMfa(false)}>Back</Button>}>
    <Form key="mfa" fields={[{ name: "code", label: "Code", required: true, auto: "one-time-code" }]} button="Continue" submit={(v) => api("/panel/login/mfa", "POST", v)} onDone={(r) => go(r, to)} /></Box>;
  return <Box title="Welcome back" sub="Sign in to your shipping panel." under={conf.data?.signup_enabled && <>New here? <Link href="/register">Create a company account</Link></>}>
    {q.get("reset") && <Note t="ok">Your password is changed. Sign in with it.</Note>}
    <Form key="login" fields={[{ name: "email", label: "Email", type: "email", required: true, auto: "username", placeholder: "you@company.com" }, { name: "password", label: "Password", type: "password", required: true, auto: "current-password" }]} extra={<p className="forgot"><Link href="/forgot">Forgot your password?</Link></p>} button="Sign in" submit={(v) => api("/panel/login", "POST", v)} onDone={(r) => r.next === "mfa" ? setMfa(true) : go(r, to)} />
  </Box>;
}

export function Register() {
  return <Box title="Create your company account" sub="You can connect stores and couriers after this step." under={<>Already have an account? <Link href="/login">Sign in</Link></>}>
    <Form fields={[{ name: "company", label: "Company name", required: true }, { name: "full_name", label: "Your name", required: true }, { name: "email", label: "Email", type: "email", required: true }, { name: "phone", label: "Phone" }, { ...PASSWORD, label: "Password" }]} button="Create account" submit={(v) => api("/panel/register", "POST", v)} onDone={() => location.assign("/overview")} />
  </Box>;
}

export function Forgot() {
  const conf = useGet("/panel/config");
  const [sent, set] = useState(false);
  return <Box title="Forgot your password?" sub="We send a link that works for a short time." under={<Link href="/login">Back to sign in</Link>}>
    {conf.data && !conf.data.email_connected && <Note t="warn">Email is not set up on this server yet, so the link cannot be sent. Ask the administrator for help.</Note>}
    {sent ? <Note t="ok">If this email has an account, the link is on its way.</Note> : <Form fields={[{ name: "email", label: "Email", type: "email", required: true }]} button="Send the link" submit={(v) => api("/panel/forgot-password", "POST", v)} onDone={() => set(true)} />}
  </Box>;
}

export function Reset() {
  const q = useSearchParams();
  return <Box title="Choose a new password"><Form fields={[PASSWORD]} button="Change password" submit={(v) => api("/panel/reset-password", "POST", { ...v, token: q.get("token"), email: q.get("email") })} onDone={() => location.assign("/login?reset=1")} /></Box>;
}

export function Invite() {
  const { token } = useParams<{ token: string }>();
  const i = useGet(`/panel/invites/${token}`);
  return <Box title="Join your team" sub={i.data ? `${i.data.company} invited ${i.data.email}.` : undefined}>
    <Load of={i}>{(d) => <Form fields={d.has_account ? [{ name: "password", label: "Your Auxoraship password", type: "password", required: true }] : [{ name: "full_name", label: "Your name", required: true }, { ...PASSWORD, label: "Choose a password" }]} button="Join" submit={(v) => api("/panel/invites/accept", "POST", { ...v, token })} onDone={(r) => r.next === "login" ? location.assign("/login") : location.assign("/overview")} />}</Load>
  </Box>;
}

export function Companies() {
  const q = useSearchParams();
  const c = useGet("/panel/companies");
  return <Box title="Choose a company" under={<Link href="/login">Sign in with another account</Link>}>
    <Load of={c}>{(d) => <div className="rows">{d.data.map((x: Row) => <button className="pick" key={x.id} onClick={async () => { await api("/panel/companies/switch", "POST", { id: x.id }); location.assign(next(q)); }}><Face name={x.name} /><b>{x.name}</b><span aria-hidden>→</span></button>)}{!d.data.length && <p className="muted">You are not a member of any company.</p>}</div>}</Load>
  </Box>;
}

/** The page a buyer sees. It never shows the full address or phone number. */
export function PublicTrack() {
  const { token } = useParams<{ token: string }>();
  const t = useGet(`/public/track/${token}`, 120000);
  const ask = (d: Row) => form({
    title: "What should the courier do?", button: "Send",
    fields: [{ name: "action", label: "Choose", type: "select", required: true, options: [["reattempt", "Deliver again on the next working day"], ["reschedule", "Deliver on another day"], ["update_address", "Correct my address"], ["update_phone", "Change my phone number"]] },
      { name: "reschedule_on", label: "Day", type: "date", required: true, show: (v) => v.action === "reschedule" }, { name: "address.line1", label: "House, street and area", required: true, show: (v) => v.action === "update_address", help: `The city stays ${d.city}.` }, { name: "address.landmark", label: "Landmark", show: (v) => v.action === "update_address" },
      { name: "phone", label: "New phone number", required: true, show: (v) => v.action === "update_phone" }, { name: "note", label: "Note for the courier" }],
    submit: (v) => api(`/public/track/${token}/ask`, "POST", v), done: "Your request is sent to the shop",
  });
  return <div className="track"><Load of={t}>{(d) => <>
    <Card><p className="muted">{d.shop}</p><h1>Order {d.order_number} <TestTag on={d.is_test} /></h1>
      <p style={{ margin: "10px 0" }}><Chip s={d.status} /></p><Stops s={d.status} />
      <p>{d.delivered_at ? <>Delivered on {time(d.delivered_at)}.</> : d.promised_delivery_on ? <>Expected by <b>{day(d.promised_delivery_on)}</b>.</> : null} {d.courier && <>{d.courier}, AWB <span className="mono">{d.awb}</span>.</>}</p>
      {d.cod_amount_minor > 0 && !d.delivered_at && <p>Keep <b>{money(d.cod_amount_minor)}</b> ready for the courier.</p>}
      {d.ask && (d.ask.waiting ? <Note>The shop has your request and will pass it to the courier.</Note> : <div style={{ marginTop: 12 }}><Note t="warn">The courier could not deliver: {label(d.ask.reason).toLowerCase()}.</Note><Button kind="main" onClick={() => ask(d)}>Tell us what to do</Button></div>)}
    </Card>
    <Card title="Progress">{d.events.length ? <ul className="line">{d.events.map((e: Row, i: number) => <li key={i}><b>{label(e.canonical_status)}</b>{e.location && <div>{e.location}</div>}<small>{time(e.occurred_at)}</small></li>)}</ul> : <p className="muted">The courier has not scanned the parcel yet.</p>}</Card>
    {(d.support?.support_email || d.support?.support_phone) && <p className="under">Need help? {d.support.support_phone} {d.support.support_email}</p>}
  </>}</Load></div>;
}

/** A buyer says whether they still want a cash order. Opening the page changes nothing. */
export function ConfirmCod() {
  const { token } = useParams<{ token: string }>();
  const o = useGet(`/public/confirm/${token}`); const [busy, setBusy] = useState(""); const [err, setErr] = useState("");
  const say = async (answer: string) => { setBusy(answer); setErr(""); try { await api(`/public/confirm/${token}`, "POST", { answer }); } catch (e) { setErr((e as Error).message); } await o.reload(); setBusy(""); };
  return <div className="track"><Load of={o}>{(d) => <><Card><p className="muted">{d.shop}</p><h1>{d.open ? "Do you want this order?" : d.cancelled ? "Your order is cancelled" : d.status === "confirmed" ? "Your order is confirmed" : "This order needs no answer any more"}</h1>
    {err && <Note t="bad">{err}</Note>}
    <p style={{ margin: "12px 0 4px" }}>Order <b>{d.order_number}</b>{d.city && <> to {d.city}</>}</p>
    <ul style={{ margin: "0 0 12px", paddingLeft: 18 }}>{d.items.map((i: Row, n: number) => <li key={n}>{i.quantity} × {i.name}</li>)}</ul>
    {!d.cancelled && <p>You pay <b>{money(d.cod_amount_minor, d.currency)}</b> in cash when it arrives.</p>}
    {d.open ? <div className="answers"><Button kind="main" busy={busy === "yes"} disabled={!!busy} onClick={() => say("yes")}>Yes, send it</Button><Button kind="danger" busy={busy === "no"} disabled={!!busy} onClick={() => say("no")}>No, cancel the order</Button></div>
      : d.status === "confirmed" && !d.cancelled && <div style={{ marginTop: 12 }}><Note t="ok">Thank you. The shop now prepares your parcel.</Note></div>}
  </Card>{(d.support?.support_email || d.support?.support_phone) && <p className="under">Need help? {d.support.support_phone} {d.support.support_email}</p>}</>}</Load></div>;
}

/** Another company's app asks to use this company's data. */
export function Consent() {
  const q = useSearchParams(); const p = q.toString();
  const me = useGet("me"); const c = useGet(me.data ? `oauth/consent?${p}` : null); const [busy, setBusy] = useState(false); const [err, setErr] = useState("");
  const here = encodeURIComponent(`/oauth/authorize?${p}`);
  if (me.error) return <Box title="Sign in first" sub="An app asks for access to your company."><a className="btn main" href={`/login?next=${here}`}>Sign in</a></Box>;
  const say = async (allow: boolean) => { setBusy(true); setErr(""); try { const r = await api("oauth/consent", "POST", { ...Object.fromEntries(q), allow }); location.assign(r.redirect_to); } catch (e) { setErr((e as Error).message); setBusy(false); } };
  return <Box title="Allow this app?" under={<a href={`/companies?next=${here}`}>Use another company</a>}><Load of={c}>{(d) => <div className="rows">
    <p><b>{d.app.name}</b> by {d.app.company} wants to use the data of <b>{me.data?.company?.name}</b>. {d.app.environment === "sandbox" && <Chip t="warn">Test</Chip>}</p>{err && <Note t="bad">{err}</Note>}
    <ul className="steps">{d.scopes.map((s: Row) => <li key={s.code} className={s.you_have_it ? "done" : ""}><span>{s.you_have_it ? "✓" : "!"}</span><span>{s.text}{!s.you_have_it && <><br /><small className="bad-text">You do not have this right yourself, so you cannot give it.</small></>}</span></li>)}</ul>
    <p className="muted">After this you go back to {d.app.returns_to}. You can take the access back under Settings, Connected apps.</p>
    <div className="form-foot"><Button disabled={busy} onClick={() => say(false)}>No</Button><Button kind="main" busy={busy} disabled={d.scopes.some((s: Row) => !s.you_have_it)} onClick={() => say(true)}>Allow</Button></div></div>}</Load></Box>;
}
