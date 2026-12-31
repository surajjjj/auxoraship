"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import { api, qs, useGet, type Page, type Row } from "@/lib/api";
import { Button, Chip, Empty, Note, Skeleton, form, toast, useUrl, type Option } from "./kit";
import { Icon } from "./icons";
import { label } from "@/lib/format";

export type Column = { key: string; label: string; get?: (r: Row) => string | number | null | undefined; cell?: (r: Row) => ReactNode; sort?: string; num?: boolean; off?: boolean };
export type Filter = { key: string; label: string; options?: Option[]; type?: "date" | "text" };
export type Bulk = { label: string; run: (ids: string[], rows: Row[]) => void | Promise<unknown>; danger?: boolean };

const read = (k: string): string[] | null => { try { return JSON.parse(localStorage.getItem(k) ?? "null"); } catch { return null; } };
const cellText = (c: Column, r: Row) => { const v = c.get ? c.get(r) : r[c.key]; return v === null || v === undefined ? "" : v; };

/** A value that a spreadsheet would run as a formula is written as plain text. */
const csv = (v: string | number) => { let s = String(v); if (typeof v === "string" && /^[=+\-@\t\r]/.test(s) && !/^-?\d+(\.\d+)?$/.test(s)) s = "'" + s; return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };

export function DataTable({ screen, endpoint, columns, filters = [], search, fixed = {}, onRow, bulk = [], empty, tools, status, every = 30000, views = true, sort: firstSort = "", rowKey = "id" }: {
  screen: string; endpoint: string; columns: Column[]; filters?: Filter[]; search?: string; fixed?: Row; onRow?: (r: Row) => void; bulk?: Bulk[]; empty?: ReactNode; tools?: ReactNode;
  /** Quick buttons above the table, for example one for each status. */
  status?: { key: string; items: { value: string; label: string; count?: number }[] }; every?: number; views?: boolean; sort?: string; rowKey?: string;
}) {
  const url = useUrl();
  const keys = [...filters.map((f) => f.key), ...(search ? ["q"] : []), ...(status ? [status.key] : [])];
  const now: Row = Object.fromEntries(keys.map((k) => [k, url.get(k)]));
  const sort = url.get("sort") || firstSort;
  const [limit, setLimit] = useState(50);
  const [trail, setTrail] = useState<string[]>([]);
  const [picked, setPicked] = useState<Map<string, Row>>(new Map());
  const [hidden, setHidden] = useState<string[]>(() => columns.filter((c) => c.off).map((c) => c.key));
  const [exporting, setExporting] = useState(false);
  const base = { ...fixed, ...now, sort };
  const sig = JSON.stringify(base) + limit;
  const last = useRef(sig);
  // eslint-disable-next-line react-hooks/refs
  const pages = last.current === sig ? trail : [];
  useEffect(() => { if (last.current !== sig) { last.current = sig; setTrail([]); setPicked(new Map()); } }, [sig]);
  useEffect(() => { const h = read("ax:cols:" + screen); if (h) setHidden(h); }, [screen]); // eslint-disable-line react-hooks/set-state-in-effect
  const got = useGet<Page>(endpoint + (endpoint.includes("?") ? "&" + qs({ ...base, limit, cursor: pages.at(-1), with_total: pages.length ? undefined : 1 }).slice(1) : qs({ ...base, limit, cursor: pages.at(-1), with_total: pages.length ? undefined : 1 })), every);
  const total = useRef<number | undefined>(undefined);
  // eslint-disable-next-line react-hooks/refs
  if (got.data?.page?.total !== undefined) total.current = got.data.page.total;
  const rows = got.data?.data ?? [];
  const show = columns.filter((c) => !hidden.includes(c.key));
  const saved = useGet<{ data: Row[] }>(views ? `views?screen=${screen}` : null);
  const filtered = keys.some((k) => now[k]);
  const setCols = (h: string[]) => { setHidden(h); localStorage.setItem("ax:cols:" + screen, JSON.stringify(h)); };
  const allPicked = rows.length > 0 && rows.every((r) => picked.has(r[rowKey]));

  const download = async () => {
    setExporting(true);
    try {
      const out: Row[] = []; let cursor: string | undefined;
      do {
        const p: Page = await api(endpoint + (endpoint.includes("?") ? "&" : "?") + qs({ ...base, limit: 200, cursor }).slice(1));
        out.push(...p.data); cursor = p.page.next_cursor;
      } while (cursor && out.length < 10000);
      const text = "\ufeff" + [show.map((c) => csv(c.label)), ...out.map((r) => show.map((c) => csv(cellText(c, r))))].map((l) => l.join(",")).join("\r\n");
      const a = document.createElement("a");
      a.href = URL.createObjectURL(new Blob([text], { type: "text/csv" }));
      a.download = `${screen}-${new Date().toISOString().slice(0, 10)}.csv`;
      a.click(); URL.revokeObjectURL(a.href);
      toast(cursor ? "The first 10,000 rows are in the file. Use Reports for all rows." : `${out.length} rows are in the file.`, cursor ? "warn" : "ok");
    } catch (e) { toast((e as Error).message, "bad"); } finally { setExporting(false); }
  };

  return <div className="table-box">
    {status && <div className="quick">{status.items.map((i) => <button key={i.value} aria-pressed={now[status.key] === i.value} onClick={() => url.set({ [status.key]: i.value })}>{i.label}{i.count !== undefined && <i>{i.count}</i>}</button>)}</div>}
    <div className="bar">
      {search && <Search key={now.q} value={now.q} placeholder={search} onChange={(q) => url.set({ q }, true)} />}
      {filters.map((f) => f.options
        ? <select key={f.key} aria-label={f.label} value={now[f.key]} onChange={(e) => url.set({ [f.key]: e.target.value })}><option value="">{f.label}: all</option>{f.options.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
        : <label key={f.key} className="inline">{f.label}<input type={f.type ?? "text"} value={now[f.key]} onChange={(e) => url.set({ [f.key]: e.target.value }, true)} /></label>)}
      {filtered && <Button kind="link" onClick={() => url.set(Object.fromEntries(keys.map((k) => [k, null])))}>Clear</Button>}
      <span className="grow" />
      {tools}
      <details className="menu"><summary className="btn plain"><Icon n="view" size={16} />View</summary><div>
        {views && <>{saved.data?.data.map((v) => <div key={v.id} className="menu-row"><button onClick={() => { url.set({ ...Object.fromEntries(keys.map((k) => [k, null])), ...v.definition.params, sort: v.definition.sort }); if (v.definition.hidden) setCols(v.definition.hidden); }}>{v.name}{v.is_shared ? " (team)" : ""}</button><button aria-label={`Delete ${v.name}`} onClick={() => api(`views/${v.id}`, "DELETE").catch((e) => toast(e.message, "bad"))}>×</button></div>)}
          <button onClick={() => form({ title: "Save this view", fields: [{ name: "name", label: "Name", required: true }, { name: "is_shared", label: "Show it to the whole team", type: "check" }], submit: (d) => api("views", "POST", { ...d, screen, definition: { params: Object.fromEntries(keys.filter((k) => now[k]).map((k) => [k, now[k]])), sort, hidden } }), done: "The view is saved" })}>Save filters and columns…</button><hr /></>}
        <b>Columns</b>{columns.map((c) => <label key={c.key}><input type="checkbox" checked={!hidden.includes(c.key)} onChange={(e) => setCols(e.target.checked ? hidden.filter((h) => h !== c.key) : [...hidden, c.key])} />{c.label}</label>)}
      </div></details>
      <Button busy={exporting} onClick={download}>{!exporting && <Icon n="download" size={16} />}Export CSV</Button>
    </div>
    {picked.size > 0 && <div className="bulk"><b>{picked.size} chosen</b>{bulk.map((b) => <Button key={b.label} small kind={b.danger ? "danger" : "plain"} onClick={() => b.run([...picked.keys()], [...picked.values()])}>{b.label}</Button>)}<Button kind="link" onClick={() => setPicked(new Map())}>Clear</Button></div>}
    {got.error && <Note t="bad">{got.error.message} <Button kind="link" onClick={got.reload}>Try again</Button></Note>}
    {!got.data && !got.error ? <Skeleton rows={8} /> : rows.length === 0 && !got.error ? (filtered ? <Empty title="Nothing matches these filters" /> : empty ?? <Empty title="Nothing here yet" />) : rows.length > 0 && <div className="scroll"><table className={got.loading ? "loading" : ""}>
      <thead><tr>{bulk.length > 0 && <th className="tick"><input type="checkbox" aria-label="Choose all on this page" checked={allPicked} onChange={() => setPicked(allPicked ? new Map() : new Map([...picked, ...rows.map((r) => [r[rowKey], r] as [string, Row])]))} /></th>}
        {show.map((c) => <th key={c.key} className={c.num ? "num" : ""} aria-sort={sort.replace("-", "") === c.sort && c.sort ? (sort.startsWith("-") ? "descending" : "ascending") : undefined}>{c.sort ? <button onClick={() => url.set({ sort: sort === "-" + c.sort ? c.sort : "-" + c.sort })}>{c.label}{sort.replace("-", "") === c.sort ? (sort.startsWith("-") ? " ↓" : " ↑") : ""}</button> : c.label}</th>)}</tr></thead>
      <tbody>{rows.map((r, i) => <tr key={r[rowKey] ?? i} className={onRow ? "click" : ""} onClick={(e) => { if (!(e.target as HTMLElement).closest("a,button,input,select,label,details")) onRow?.(r); }}>
        {bulk.length > 0 && <td className="tick"><input type="checkbox" aria-label="Choose" checked={picked.has(r[rowKey])} onChange={() => setPicked((o) => { const n = new Map(o); if (!n.delete(r[rowKey])) n.set(r[rowKey], r); return n; })} /></td>}
        {show.map((c, k) => <td key={c.key} className={c.num ? "num" : ""}>{onRow && k === 0 ? <button className="rowlink" onClick={() => onRow(r)}>{c.cell ? c.cell(r) : cellText(c, r) || "–"}</button> : c.cell ? c.cell(r) : cellText(c, r) === "" ? "–" : cellText(c, r)}</td>)}
      </tr>)}</tbody></table></div>}
    {rows.length > 0 && <div className="pager"><span>{total.current !== undefined ? `${total.current.toLocaleString("en-IN")} in all` : ""}</span>
      <select aria-label="Rows on a page" value={limit} onChange={(e) => setLimit(Number(e.target.value))}>{[25, 50, 100, 200].map((n) => <option key={n} value={n}>{n} rows</option>)}</select>
      <Button small disabled={!pages.length} onClick={() => setTrail(pages.slice(0, -1))}>Previous</Button><span>Page {pages.length + 1}</span><Button small disabled={!got.data?.page?.has_more} onClick={() => setTrail([...pages, got.data!.page.next_cursor!])}>Next</Button></div>}
  </div>;
}

function Search({ value, placeholder, onChange }: { value: string; placeholder: string; onChange: (v: string) => void }) {
  const [t, set] = useState(value);
  return <form className="search" role="search" onSubmit={(e) => { e.preventDefault(); onChange(t.trim()); }}><Icon n="search" /><input type="search" aria-label={placeholder} placeholder={placeholder} value={t} onChange={(e) => { set(e.target.value); if (!e.target.value) onChange(""); }} onBlur={() => t.trim() !== value && onChange(t.trim())} /></form>;
}
export const chipCol = (key = "status", name = "Status"): Column => ({ key, label: name, get: (r) => label(r[key]), cell: (r) => <Chip s={r[key]} /> });
export const opts = (s: string): Option[] => s.split(" ").map((k) => [k, label(k)]);
