"use client";

import { useRef, useState } from "react";
import { api, useGet, type Row } from "@/lib/api";
import { label, time, today } from "@/lib/format";
import { useMe } from "@/lib/me";
import { Button, Empty, Form, Head, Load, Modal, Note, open, watchJob, type Field } from "@/ui/kit";
import { Icon } from "@/ui/icons";
import { DataTable, chipCol } from "@/ui/table";

const TYPES: Record<string, [string, string, string]> = {
  orders: ["Orders", "orders:write", "One line for each product. Lines with the same order number become one order."], products: ["Products", "inventory:write", "One line for each SKU."], inventory: ["Stock count", "inventory:write", "Sets the counted number of pieces for each SKU and warehouse."],
  rate_card: ["Courier prices", "rates:write", "Zone prices for a draft rate card."], courier_invoice: ["Courier bill", "finance:write", "Each line is compared with what we expected to pay."], cod_remittance: ["COD payment", "finance:write", "Each AWB is compared with the cash the courier collected."],
};

/** Upload, check the columns, start. */
export const importFile = (type: string) => open((close) => <Import type={type} close={close} />);

function Import({ type, close }: { type: string; close: () => void }) {
  const [f, setF] = useState<Row | null>(null); const [err, setErr] = useState(""); const [busy, setBusy] = useState(false); const input = useRef<HTMLInputElement>(null);
  const fields = useGet(`imports/fields/${type}`);
  const bill = ["courier_invoice", "cod_remittance"].includes(type);
  const acc = useGet(bill ? "wallets?limit=200" : null); const cards = useGet(type === "rate_card" ? "rate-cards?status=draft&limit=200" : null); const ch = useGet(type === "orders" ? "sales-channels" : null); const wh = useGet(type === "orders" ? "warehouses?limit=200" : null);
  const up = async (file?: File) => { if (!file) return; setBusy(true); setErr(""); const b = new FormData(); b.set("file", file); b.set("for", "import"); b.set("type", type); try { setF(await api("files", "POST", b, true)); } catch (e) { setErr((e as Error).message); } finally { setBusy(false); } };
  const account: Field = { name: "options.integration_account_id", label: "Courier account", type: "select", required: true, options: (acc.data?.data ?? []).map((a: Row) => [a.integration_account_id, a.provider_name]) };
  const extra: Field[] = type === "orders" ? [{ name: "options.sales_channel_id", label: "Store", type: "select", half: true, placeholder: "File imports", options: (ch.data?.data ?? []).filter((c: Row) => ["api", "manual", "file"].includes(c.type)).map((c: Row) => [c.id, c.name]) }, { name: "options.warehouse_id", label: "Warehouse", type: "select", half: true, placeholder: "Choose automatically", options: (wh.data?.data ?? []).map((w: Row) => [w.id, w.name]) }]
    : type === "rate_card" ? [{ name: "options.rate_card_id", label: "Draft rate card", type: "select", required: true, options: (cards.data?.data ?? []).map((c: Row) => [c.id, c.name]), help: "First make a draft card. Its price lines are replaced." }]
      : type === "courier_invoice" ? [account, { name: "options.invoice_number", label: "Bill number", required: true, half: true }, { name: "options.due_on", label: "Pay until", type: "date", half: true }, { name: "options.period_start", label: "From", type: "date", required: true, half: true }, { name: "options.period_end", label: "To", type: "date", required: true, half: true }]
        : type === "cod_remittance" ? [account, { name: "options.provider_reference", label: "Payment reference", required: true, half: true }, { name: "options.remitted_on", label: "Paid on", type: "date", required: true, half: true }, { name: "options.bank_utr", label: "Bank UTR", half: true }, { name: "options.deductions_minor", label: "Kept back by the courier", type: "money", half: true }] : [];
  return <Modal title={`Import: ${TYPES[type][0]}`} wide onClose={close}><p style={{ marginBottom: 12 }}>{TYPES[type][2]} Use a CSV or Excel (.xlsx) file up to 20 MB, with the column names in the first line.</p>
    {err && <Note t="bad">{err}</Note>}
    <Load of={fields}>{(d) => !f ? <><input ref={input} type="file" hidden accept=".csv,.xlsx" onChange={(e) => up(e.target.files?.[0])} /><div className="actions"><Button kind="main" busy={busy} onClick={() => input.current?.click()}>Choose a file</Button><Button onClick={() => { const a = document.createElement("a"); a.href = URL.createObjectURL(new Blob(["\ufeff" + d.fields.map((x: Row) => x.label).join(",") + "\r\n"], { type: "text/csv" })); a.download = `${type}-example.csv`; a.click(); }}>Download an empty file</Button></div></>
      : <Form button="Start the import" initial={{ mapping: f.mapping, options: { remitted_on: today() } }} fields={[...extra, { name: "t", type: "title", label: `Columns in ${f.name}` }, ...d.fields.map((x: Row): Field => ({ name: `mapping.${x.key}`, label: x.label, type: "select", required: x.required, half: true, placeholder: "Not in this file", options: f.header.filter(Boolean).map((h: string) => [h, h]), help: f.mapping[x.key] ? `First line: ${f.sample[0]?.[f.header.indexOf(f.mapping[x.key])] ?? ""}` : undefined }))]}
        submit={(v) => api("imports", "POST", { type, file_key: f.file_key, mapping: v.mapping, options: Object.fromEntries(Object.entries(v.options ?? {}).filter(([, x]) => x !== null)) })} onDone={(j) => { close(); watchJob(`Import: ${TYPES[type][0]}`, j); }} />}</Load></Modal>;
}

const ICON: Record<string, string> = { orders: "orders", products: "shipments", stock: "inventory", inventory: "inventory", rate_card: "couriers", rate_cards: "couriers", courier_invoice: "invoices", courier_invoices: "invoices", cod_remittance: "cod", cod_remittances: "cod" };
export function Imports() {
  const me = useMe();
  return <><Head title="File imports" sub="Good lines are imported. Bad lines are listed with the reason, so you can correct them." />
    <div className="cards" style={{ marginBottom: 16 }}>{Object.entries(TYPES).filter(([, t]) => me.can(t[1])).map(([k, t]) => <div key={k} className="tile"><span className="who"><i className="badge"><Icon n={ICON[k] ?? "imports"} /></i><b>{t[0]}</b></span><p>{t[2]}</p><div className="actions"><Button small onClick={() => importFile(k)}>Import</Button></div></div>)}</div>
    <DataTable screen="imports" endpoint="imports" filters={[{ key: "type", label: "Type", options: Object.entries(TYPES).map(([k, t]) => [k, t[0]]) }]} columns={[{ key: "type", label: "Type", get: (r) => TYPES[r.type]?.[0] ?? label(r.type) }, { key: "created_at", label: "Started", get: (r) => time(r.created_at) }, { key: "total", label: "Lines", num: true }, { key: "failed", label: "Not imported", num: true }, chipCol(), { key: "do", label: "", get: () => "", cell: (r) => <Button small onClick={() => watchJob("Import result", r)}>Details</Button> }]} empty={<Empty title="No imports yet" />} /></>;
}
