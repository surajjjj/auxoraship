"use client";

import type { Row } from "@/lib/api";
import { label } from "@/lib/format";
import { Button } from "./kit";

type Meta = { fields: Record<string, [string, string]>; ops: Record<string, string> };
type One = { field: string; op: string; value?: unknown };
const NUMBER = ["eq", "neq", "gt", "gte", "lt", "lte", "exists", "missing"];
const TEXT = ["eq", "neq", "in", "not_in", "contains", "exists", "missing"];
const CHOICE = ["eq", "neq", "in", "not_in"];

const split = (v: Row): { mode: "all" | "any"; list: One[]; deep: boolean } => {
  const mode = v?.any ? "any" : "all";
  const list = (v?.[mode] ?? (v?.field ? [v] : [])) as One[];
  return { mode, list, deep: list.some((x) => !x.field && Object.keys(x).length > 0) };
};

/** Edits a flat list of conditions. Nested groups made through the API are shown, not changed. */
export function Conditions({ value, set, meta }: { value: Row; set: (v: Row) => void; meta: Meta }) {
  const { mode, list, deep } = split(value ?? {});
  if (deep) return <div><p className="muted">These conditions have nested groups that were made through the API. They stay as they are.</p><pre>{JSON.stringify(value, null, 2)}</pre></div>;
  const put = (l: One[], m = mode) => set(l.length ? { [m]: l } : {});
  const change = (i: number, x: Partial<One>) => put(list.map((c, k) => (k === i ? { ...c, ...x } : c)));
  return <div className="rows">
    {list.length > 1 && <select aria-label="How to join" value={mode} onChange={(e) => put(list, e.target.value as "all" | "any")}><option value="all">All of these must be true</option><option value="any">Any one of these is enough</option></select>}
    {list.map((c, i) => {
      const type = meta.fields[c.field]?.[1] ?? "text";
      const choices = type.includes(",") ? type.split(",") : null;
      const ops = type === "number" ? NUMBER : choices ? CHOICE : type === "yes_no" ? ["eq"] : TEXT;
      const none = ["exists", "missing"].includes(c.op);
      return <div key={i} className="rowline" style={{ gridTemplateColumns: "minmax(0,1.3fr) minmax(0,1fr) minmax(0,1fr) auto" }}>
        <select aria-label="What" value={c.field} onChange={(e) => { const t = meta.fields[e.target.value][1]; change(i, { field: e.target.value, op: "eq", value: t === "yes_no" ? true : t.includes(",") ? t.split(",")[0] : "" }); }}>{Object.entries(meta.fields).map(([k, [n]]) => <option key={k} value={k}>{n}</option>)}</select>
        <select aria-label="How" value={c.op} onChange={(e) => change(i, { op: e.target.value })}>{ops.map((o) => <option key={o} value={o}>{meta.ops[o]}</option>)}</select>
        {none ? <span /> : type === "yes_no" ? <select aria-label="Value" value={String(c.value)} onChange={(e) => change(i, { value: e.target.value === "true" })}><option value="true">Yes</option><option value="false">No</option></select>
          : choices && !["in", "not_in"].includes(c.op) ? <select aria-label="Value" value={String(c.value ?? "")} onChange={(e) => change(i, { value: e.target.value })}>{choices.map((k) => <option key={k} value={k}>{label(k)}</option>)}</select>
            : <input aria-label="Value" type={type === "number" ? "number" : "text"} step="any" placeholder={["in", "not_in"].includes(c.op) ? "one, two, three" : ""} value={String(c.value ?? "")} onChange={(e) => change(i, { value: type === "number" && e.target.value !== "" ? Number(e.target.value) : e.target.value })} />}
        <Button small aria-label="Remove" onClick={() => put(list.filter((_, k) => k !== i))}>×</Button>
      </div>;
    })}
    <div><Button small onClick={() => put([...list, { field: "order.total", op: "gte", value: "" }])}>Add a condition</Button>{!list.length && <span className="muted"> No conditions: it always applies.</span>}</div>
  </div>;
}

export function conditionText(v: Row, meta: Meta | null): string {
  if (!v || !Object.keys(v).length) return "Always";
  if (!meta) return "…";
  if (v.field) return `${meta.fields[v.field]?.[0] ?? v.field} ${meta.ops[v.op] ?? v.op} ${v.value === undefined ? "" : Array.isArray(v.value) ? v.value.join(", ") : label(String(v.value))}`.trim();
  const mode = v.any ? "any" : "all";
  return (v[mode] as Row[]).map((x) => (x.field ? conditionText(x, meta) : `(${conditionText(x, meta)})`)).join(mode === "any" ? " or " : " and ");
}
