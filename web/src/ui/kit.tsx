"use client";

import Link from "next/link";
import { usePathname, useSearchParams } from "next/navigation";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { ApiError, api, changed, type Loaded, type Row } from "@/lib/api";
import { label, tone } from "@/lib/format";
import { Icon } from "./icons";

/* eslint-disable @typescript-eslint/no-explicit-any */
type Kind = "main" | "plain" | "danger" | "link";
export function Button({ kind = "plain", busy, small, children, ...p }: { kind?: Kind; busy?: boolean; small?: boolean } & React.ButtonHTMLAttributes<HTMLButtonElement>) {
  return <button type="button" {...p} disabled={p.disabled || busy} className={`btn ${kind} ${small ? "small" : ""} ${p.className ?? ""}`}>{busy && <span className="spin" aria-hidden />}{children}</button>;
}

/** A button that runs an action, shows that it works, and reports what went wrong. */
export function Act({ run, done, kind, small, children, ask, disabled, title }: { run: () => Promise<unknown>; done?: string; kind?: Kind; small?: boolean; children: ReactNode; ask?: string; disabled?: boolean; title?: string }) {
  const [busy, set] = useState(false);
  return <Button kind={kind} small={small} busy={busy} disabled={disabled} title={title} onClick={async (e) => {
    e.stopPropagation();
    if (ask && !(await confirm(String(typeof children === "string" ? children : "Are you sure?"), ask, kind === "danger"))) return;
    set(true);
    try { await run(); if (done) toast(done); } catch (x) { toast((x as Error).message, "bad"); } finally { set(false); }
  }}>{children}</Button>;
}

export const Chip = ({ s, children, t }: { s?: string | null; children?: ReactNode; t?: string }) => s || children ? <span className={`chip ${t ?? tone(s)}`}>{children ?? label(s)}</span> : <>–</>;
export const TestTag = ({ on }: { on?: boolean }) => on ? <span className="chip test" title="Made with the test courier. No real parcel.">TEST</span> : null;
export const Mono = ({ children }: { children: ReactNode }) => <span className="mono">{children}</span>;
export const Note = ({ t = "info", children }: { t?: "info" | "warn" | "bad" | "ok"; children: ReactNode }) => <div className={`note ${t}`} role={t === "bad" ? "alert" : undefined}>{children}</div>;
const first = (n: string) => n.trim().split(/\s+/).slice(0, 2).map((x) => x[0] ?? "").join("").toUpperCase();
/** Initials on a colour that stays the same for a name. */
export const Face = ({ name }: { name?: string | null }) => { const n = name || "?"; let h = 0; for (const c of n) h = (h * 31 + c.charCodeAt(0)) % 9973; return <span className={`face t${h % 5}`} aria-hidden>{first(n)}</span>; };
export const Person = ({ name, children }: { name?: string | null; children?: ReactNode }) => <span className="person"><Face name={name} /><span>{name || "–"}<small>{children}</small></span></span>;
export const Pay = ({ m }: { m?: string | null }) => <span className={`pay ${m && m !== "prepaid" ? "cod" : ""}`}>{label(m)}</span>;

const LINE: [string, string[]][] = [["Booked", ["booked", "pickup_scheduled"]], ["Picked up", ["picked_up"]], ["On the way", ["in_transit"]], ["Out for delivery", ["out_for_delivery", "ndr"]], ["Delivered", ["delivered"]]];
const BACK: [string, string[]][] = [["Booked", []], ["Not delivered", ["ndr"]], ["Coming back", ["rto_initiated"]], ["On the way back", ["rto_in_transit"]], ["Back with you", ["rto_delivered"]]];
/** The stops of a parcel. Statuses without a place on the line, such as cancelled, show nothing. */
export function Stops({ s }: { s: string }) {
  const line = s.startsWith("rto") ? BACK : LINE; const at = line.findIndex((x) => x[1].includes(s));
  if (at < 0) return null;
  return <ol className="stops" aria-label={label(s)}>{line.map(([name], i) => <li key={name} className={i === at ? "done now" : i < at ? "done" : ""}><span>{i <= at && <Icon n="check" size={14} />}</span>{i === at && s === "ndr" ? "Not delivered" : name}</li>)}</ol>;
}

/** An open box: nothing in it yet. */
const EmptyBox = () => <svg width="112" height="84" viewBox="0 0 112 84" aria-hidden><ellipse cx="56" cy="76" rx="44" ry="6" fill="#dfe6e4" /><path d="M22 34 56 46v32L22 64z" fill="#d6a46a" /><path d="M90 34 56 46v32l34-14z" fill="#b98449" /><path d="M22 34 56 24l34 10-34 12z" fill="#7d5226" /><path d="M22 34 8 24l34-11 14 11z" fill="#ecc793" /><path d="M90 34l14-10L70 13 56 24z" fill="#e0b479" /><path d="M29 52l12 4.300v9L29 60.500z" fill="#fff" /></svg>;
export const Empty = ({ title, children }: { title: string; children?: ReactNode }) => <div className="empty"><EmptyBox /><b>{title}</b>{children && <div>{children}</div>}</div>;
export const Skeleton = ({ rows = 4 }: { rows?: number }) => <div className="skeleton" aria-label="Loading">{Array.from({ length: rows }, (_, i) => <span key={i} />)}</div>;

export function Head({ title, sub, children }: { title: string; sub?: ReactNode; children?: ReactNode }) {
  useEffect(() => { document.title = `${title} · Auxoraship`; }, [title]);
  return <header className="head"><div><h1>{title}</h1>{sub && <p>{sub}</p>}</div><div className="actions">{children}</div></header>;
}
export const Card = ({ title, actions, children, className }: { title?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string }) => <section className={`card ${className ?? ""}`}>{(title || actions) && <div className="card-head"><h2>{title}</h2><div className="actions">{actions}</div></div>}{children}</section>;
export const KV = ({ items }: { items: [string, ReactNode][] }) => <dl className="kv">{items.filter(([, v]) => v !== undefined).map(([k, v]) => <div key={k}><dt>{k}</dt><dd>{v === null || v === "" ? "–" : v}</dd></div>)}</dl>;

/** Shows a loaded record, or why it is not there. */
export function Load<T>({ of, children, rows }: { of: Loaded<T>; children: (d: T) => ReactNode; rows?: number }) {
  if (of.data) return <>{children(of.data)}</>;
  if (of.error) return <Note t="bad">{of.error.message} <Button kind="link" onClick={of.reload}>Try again</Button></Note>;
  return <Skeleton rows={rows} />;
}

/** Values kept in the address bar, so a view can be shared and the back button works. */
export function useUrl() {
  const q = useSearchParams();
  const path = usePathname();
  const set = (o: Record<string, string | null | undefined>, replace = false) => {
    const p = new URLSearchParams(window.location.search);
    for (const [k, v] of Object.entries(o)) if (v) p.set(k, v); else p.delete(k);
    const s = p.toString();
    window.history[replace ? "replaceState" : "pushState"](null, "", s ? `${path}?${s}` : path);
  };
  return { get: (k: string) => q.get(k) ?? "", set, q };
}

/** `param` names the word in the address. Tabs inside another tab use their own word. */
export function Tabs({ tabs, param = "tab" }: { param?: string; tabs: { id: string; label: string; show?: boolean; count?: number; body: () => ReactNode }[] }) {
  const url = useUrl();
  const list = tabs.filter((t) => t.show !== false);
  const now = list.find((t) => t.id === url.get(param)) ?? list[0];
  const path = usePathname();
  if (!now) return <Empty title="Your role cannot see this page" />;
  return <>
    <nav className="tabs" aria-label="Sections">{list.map((t) => <Link key={t.id} href={param === "tab" ? `${path}?tab=${t.id}` : `${path}?tab=${url.get("tab")}&${param}=${t.id}`} aria-current={t === now ? "page" : undefined}>{t.label}{t.count ? <i>{t.count}</i> : null}</Link>)}</nav>
    <div key={now.id}>{now.body()}</div>
  </>;
}

// ---- Dialogs that any code can open

type Dialog = { id: number; node: (close: () => void) => ReactNode };
let dialogs: Dialog[] = [];
let toasts: { id: number; text: string; t: string }[] = [];
let tell: () => void = () => {};
let next = 1;
export function open(node: Dialog["node"]) {
  const id = next++;
  dialogs = [...dialogs, { id, node }];
  tell();
  return () => { dialogs = dialogs.filter((d) => d.id !== id); tell(); };
}
export function toast(text: string, t: "ok" | "bad" | "warn" = "ok") {
  const id = next++;
  toasts = [...toasts.slice(-3), { id, text, t }];
  tell();
  setTimeout(() => { toasts = toasts.filter((x) => x.id !== id); tell(); }, t === "ok" ? 4000 : 9000);
}
export function Dialogs() {
  const [, set] = useState(0);
  useEffect(() => { tell = () => set((n) => n + 1); return () => { tell = () => {}; }; }, []);
  return <>
    {dialogs.map((d) => <div key={d.id}>{d.node(() => { dialogs = dialogs.filter((x) => x.id !== d.id); tell(); })}</div>)}
    <div className="toasts" role="status" aria-live="polite">{toasts.map((t) => <div key={t.id} className={`toast ${t.t}`}>{t.text}<button aria-label="Close" onClick={() => { toasts = toasts.filter((x) => x.id !== t.id); tell(); }}>×</button></div>)}</div>
  </>;
}

export function Modal({ title, wide, onClose, children, foot }: { title: string; wide?: boolean; onClose: () => void; children: ReactNode; foot?: ReactNode }) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => { const d = ref.current!; if (!d.open) d.showModal(); return () => d.close(); }, []);
  return <dialog ref={ref} className={`modal ${wide ? "wide" : ""}`} aria-label={title} onCancel={(e) => { e.preventDefault(); onClose(); }}>
    <div className="modal-head"><h2>{title}</h2><button aria-label="Close" className="x" onClick={onClose}>×</button></div>
    <div className="modal-body">{children}</div>
    {foot && <div className="modal-foot">{foot}</div>}
  </dialog>;
}

export function Drawer({ title, onClose, children, actions }: { title: ReactNode; onClose: () => void; children: ReactNode; actions?: ReactNode }) {
  useEffect(() => {
    const k = (e: KeyboardEvent) => { if (e.key === "Escape" && !document.querySelector("dialog[open]")) onClose(); };
    window.addEventListener("keydown", k);
    return () => window.removeEventListener("keydown", k);
  });
  return <><div className="shade" onClick={onClose} /><aside className="drawer" aria-label="Details">
    <div className="drawer-head"><h2>{title}</h2><button aria-label="Close" className="x" onClick={onClose}>×</button></div>
    {actions && <div className="drawer-actions">{actions}</div>}
    <div className="drawer-body">{children}</div>
  </aside></>;
}

export function confirm(title: string, text: string, danger = false): Promise<boolean> {
  return new Promise((ok) => open((close) => { const end = (v: boolean) => { close(); ok(v); }; return <Modal title={title} onClose={() => end(false)} foot={<><Button onClick={() => end(false)}>Back</Button><Button kind={danger ? "danger" : "main"} onClick={() => end(true)} autoFocus>{title}</Button></>}><p>{text}</p></Modal>; }));
}

/** Shows a secret once, with a copy button. */
export const reveal = (title: string, text: string, value: string) => open((close) => <Modal title={title} onClose={close} foot={<Button kind="main" onClick={close}>I have saved it</Button>}><p>{text}</p><Copy value={value} /></Modal>);
export function Copy({ value }: { value: string }) {
  return <div className="copy"><code>{value}</code><Button small onClick={async () => { await navigator.clipboard.writeText(value); toast("Copied"); }}>Copy</Button></div>;
}

// ---- Forms

export type Option = [string, string];
export type Field = {
  auto?: string;
  name: string; label?: string; type?: "text" | "password" | "email" | "number" | "money" | "cm" | "percent" | "select" | "check" | "date" | "time" | "area" | "multi" | "list" | "title" | "custom";
  options?: Option[]; required?: boolean; help?: ReactNode; half?: boolean; placeholder?: string; show?: (v: Row) => boolean; min?: number; max?: number;
  render?: (value: any, set: (v: any) => void, all: Row) => ReactNode;
};
const pathGet = (o: any, p: string) => p.split(".").reduce((x, k) => x?.[k], o);
export const pathSet = (o: Row, p: string, v: unknown) => { const k = p.split("."); let x: any = o; k.slice(0, -1).forEach((n) => { x = x[n] ??= {}; }); x[k[k.length - 1]] = v; };
const SCALE: Record<string, number> = { money: 100, cm: 10, percent: 100 };

const toText = (f: Field, v: any) => {
  if (f.type === "check") return !!v;
  if (f.type === "multi" || f.type === "custom") return v ?? (f.type === "multi" ? [] : null);
  if (v === null || v === undefined) return "";
  if (SCALE[f.type ?? ""]) return String(v / SCALE[f.type!]);
  if (f.type === "list") return (v as string[]).join("\n");
  if (f.type === "date") return String(v).slice(0, 10);
  if (f.type === "time") return String(v).slice(0, 5);
  return String(v);
};
const fromText = (f: Field, v: any) => {
  if (["check", "multi", "custom"].includes(f.type ?? "")) return v;
  if (f.type === "list") return String(v).split(/[\n,]/).map((x) => x.trim()).filter(Boolean);
  if (v === "") return null;
  if (SCALE[f.type ?? ""]) return Math.round(Number(v) * SCALE[f.type!]);
  if (f.type === "number") return Number(v);
  return typeof v === "string" && f.type !== "password" ? v.trim() : v;
};

export function Form({ fields, initial = {}, submit, button = "Save", onDone, extra, keep }: { fields: Field[] | ((v: Row) => Field[]); initial?: Row; submit: (v: Row) => Promise<unknown>; button?: string; onDone?: (r: any) => void; extra?: ReactNode; keep?: boolean }) {
  const list = (v: Row) => typeof fields === "function" ? fields(v) : fields;
  const [v, setV] = useState<Row>(() => Object.fromEntries(list(initial).map((f) => [f.name, toText(f, pathGet(initial, f.name))])));
  const [err, setErr] = useState<Record<string, string>>({});
  const [top, setTop] = useState("");
  const [busy, setBusy] = useState(false);
  const all = list(v).filter((f) => !f.show || f.show(v));
  const val = (f: Field) => v[f.name] ?? toText(f, pathGet(initial, f.name));
  const set = (n: string, x: any) => { setV((o) => ({ ...o, [n]: x })); setErr((o) => ({ ...o, [n]: "" })); };
  const go = async (e: React.FormEvent) => {
    e.preventDefault();
    const out: Row = {}; const bad: Record<string, string> = {};
    for (const f of all) {
      if (f.type === "title") continue;
      const x = fromText(f, val(f));
      if (f.required && (x === null || x === "" || (Array.isArray(x) && !x.length))) bad[f.name] = "Fill this in.";
      if (typeof x === "number" && Number.isNaN(x)) bad[f.name] = "Enter a number.";
      pathSet(out, f.name, x);
    }
    setErr(bad); setTop("");
    if (Object.keys(bad).length) return;
    setBusy(true);
    try {
      const r = await submit(out);
      setBusy(false);
      onDone?.(r);
    } catch (x) {
      setBusy(false);
      const a = x as ApiError; const names = new Set(all.map((f) => f.name)); const found: Record<string, string> = {}; const rest: string[] = [];
      for (const i of a.errors ?? []) { const n = names.has(i.field) ? i.field : [...names].find((k) => i.field.startsWith(k + ".")); if (n) found[n] ??= i.message; else rest.push(i.message); }
      setErr(found); setTop(Object.keys(found).length && !rest.length ? "" : rest[0] ?? a.message);
    }
  };
  return <form onSubmit={go} noValidate className="form">
    {top && <Note t="bad">{top}</Note>}
    <div className="fields">{all.map((f) => f.type === "title" ? <h3 key={f.name}>{f.label}</h3> : <FieldRow key={f.name} f={f} v={val(f)} set={(x) => set(f.name, x)} err={err[f.name]} all={v} />)}</div>
    {extra}
    <div className={keep ? "form-foot keep" : "form-foot"}><Button kind="main" type="submit" busy={busy}>{button}</Button></div>
  </form>;
}

function FieldRow({ f, v, set, err, all }: { f: Field; v: any; set: (v: any) => void; err?: string; all: Row }) {
  const id = "f-" + f.name;
  const p = { id, "aria-invalid": !!err, "aria-describedby": err || f.help ? id + "-h" : undefined };
  const type = f.type ?? "text";
  const [seen, setSeen] = useState(false);
  let input: ReactNode;
  if (type === "select") input = <select {...p} value={v} onChange={(e) => set(e.target.value)}>{!f.options?.some(([k]) => k === "") && <option value="">{f.placeholder ?? "Choose"}</option>}{f.options?.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>;
  else if (type === "area" || type === "list") input = <textarea {...p} rows={type === "list" ? 3 : 4} value={v} placeholder={f.placeholder} onChange={(e) => set(e.target.value)} />;
  else if (type === "multi") input = <div className="checks" role="group" aria-label={f.label}>{f.options?.map(([k, l]) => <label key={k}><input type="checkbox" checked={v.includes(k)} onChange={(e) => set(e.target.checked ? [...v, k] : v.filter((x: string) => x !== k))} />{l}</label>)}</div>;
  else if (type === "custom") input = f.render!(v, set, all);
  else if (type === "check") return <div className={`field ${f.half ? "half" : ""}`}><label className="check"><input {...p} type="checkbox" checked={v} onChange={(e) => set(e.target.checked)} />{f.label}</label>{(err || f.help) && <small id={id + "-h"} className={err ? "err" : ""}>{err || f.help}</small>}</div>;
  else if (type === "password") input = <span className="secret"><input {...p} type={seen ? "text" : "password"} value={v} placeholder={f.placeholder} autoComplete={f.auto ?? "new-password"} onChange={(e) => set(e.target.value)} /><button type="button" onClick={() => setSeen(!seen)} aria-label={seen ? "Hide the password" : "Show the password"}>{seen ? "Hide" : "Show"}</button></span>;
  else {
    const n = ["number", "money", "cm", "percent"].includes(type);
    const unit = { money: "₹", cm: "cm", percent: "%" }[type as string];
    input = <span className={unit ? "unit" : ""} data-unit={unit}><input {...p} type={n ? "number" : type} step={n ? "any" : undefined} min={f.min} max={f.max} inputMode={n ? "decimal" : undefined} value={v} placeholder={f.placeholder} autoComplete={f.auto} onChange={(e) => set(e.target.value)} /></span>;
  }
  return <div className={`field ${f.half ? "half" : ""}`}>{f.label && <label htmlFor={id}>{f.label}{f.required && <b aria-hidden> *</b>}</label>}{input}{(err || f.help) && <small id={id + "-h"} className={err ? "err" : ""}>{err || f.help}</small>}</div>;
}

/** Opens a form in a dialog. Errors from the server appear next to their field. */
export function form(o: { title: string; intro?: ReactNode; fields: Field[] | ((v: Row) => Field[]); initial?: Row; submit: (v: Row) => Promise<unknown>; button?: string; done?: string | ((r: any) => void); wide?: boolean }) {
  open((close) => <Modal title={o.title} wide={o.wide} onClose={close}>
    {o.intro && <div className="intro">{o.intro}</div>}
    <Form fields={o.fields} initial={o.initial} submit={o.submit} button={o.button} onDone={(r) => { close(); if (typeof o.done === "string") toast(o.done); else o.done?.(r); }} />
  </Modal>);
}

/** Follows a background job and shows what happened to each record. */
export function watchJob(title: string, job: Row, name: (id: string) => string = (x) => x, after?: string) {
  open((close) => <Job title={title} first={job} close={close} name={name} after={after} />);
}
function Job({ title, first, close, name, after }: { title: string; first: Row; close: () => void; name: (id: string) => string; after?: string }) {
  const [j, set] = useState<Row>(first);
  const [err, setErr] = useState("");
  const live = ["queued", "running"].includes(j.status);
  useEffect(() => {
    if (!live) { changed(); return; }
    const t = setInterval(async () => { try { set(await api(`jobs/${first.id}`)); setErr(""); } catch (e) { setErr((e as Error).message); } }, 1200);
    return () => clearInterval(t);
  }, [live, first.id]);
  const bad = (j.results ?? []).filter((r: Row) => r.error);
  return <Modal title={title} onClose={close} foot={<Button kind="main" onClick={close}>{live ? "Work goes on, close" : "Close"}</Button>}>
    {err && <Note t="bad">{err}</Note>}
    <p><Chip s={j.status} /> {j.succeeded ?? 0} done{j.failed ? `, ${j.failed} failed` : ""}{j.total ? ` of ${j.total}` : ""}.</p>
    {j.total > 0 && <progress max={j.total} value={(j.succeeded ?? 0) + (j.failed ?? 0)} />}
    {after && !live && j.succeeded > 0 && <p className="muted">{after}</p>}
    {j.document?.url && <p><a className="btn main" href={j.document.url} target="_blank" rel="noreferrer">Open the PDF</a></p>}
    {bad.length > 0 && <table className="mini"><tbody>{bad.slice(0, 100).map((r: Row, i: number) => <tr key={i}><td>{name(r.reference ?? r.id)}</td><td className="bad-text">{r.error}</td></tr>)}</tbody></table>}
  </Modal>;
}
