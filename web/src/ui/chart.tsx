"use client";

import { useState } from "react";
import type { Row } from "@/lib/api";
import { day, num } from "@/lib/format";
import { Button } from "./kit";

type Series = { key: string; name: string; color: string; fill?: boolean };
/** Counts per day as lines, with a crosshair, a legend and the same numbers as a table. */
export function DayLines({ rows, series }: { rows: Row[]; series: Series[] }) {
  const [at, set] = useState<number | null>(null);
  const [table, setTable] = useState(false);
  const W = 900, H = 240, L = 40, R = 14, T = 10, B = 26;
  const max = Math.max(1, ...rows.flatMap((r) => series.map((s) => Number(r[s.key]))));
  const step = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 50000, 100000].find((x) => max / x <= 4) ?? 500000;
  const top = Math.ceil(max / step) * step;
  const x = (i: number) => L + (i * (W - L - R)) / Math.max(1, rows.length - 1);
  const y = (v: number) => T + (1 - v / top) * (H - T - B);
  const every = Math.ceil(rows.length / 7);
  const pick = (e: React.PointerEvent<SVGSVGElement>) => { const b = e.currentTarget.getBoundingClientRect(); set(Math.max(0, Math.min(rows.length - 1, Math.round((((e.clientX - b.left) / b.width) * W - L) / ((W - L - R) / Math.max(1, rows.length - 1)))))); };
  return <div>
    <div className="legend">{series.map((s) => <span key={s.key}><i style={{ background: s.color }} />{s.name}</span>)}<span className="grow" /><Button kind="link" onClick={() => setTable(!table)}>{table ? "Show the chart" : "Show as a table"}</Button></div>
    {table ? <div className="scroll" style={{ maxHeight: 280 }}><table className="mini"><thead><tr><th>Day</th>{series.map((s) => <th key={s.key} className="num">{s.name}</th>)}</tr></thead><tbody>{[...rows].reverse().map((r) => <tr key={r.day}><td>{day(r.day)}</td>{series.map((s) => <td key={s.key} className="num">{num(r[s.key])}</td>)}</tr>)}</tbody></table></div>
      : <div className="chart"><svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`${series.map((s) => s.name).join(", ")} for each day`} onPointerMove={pick} onPointerLeave={() => set(null)}>
        {Array.from({ length: top / step + 1 }, (_, i) => i * step).map((v) => <g key={v}><line x1={L} x2={W - R} y1={y(v)} y2={y(v)} stroke="#e4eae8" /><text x={L - 8} y={y(v) + 4} textAnchor="end" fontSize="12" fill="#55686c">{num(v)}</text></g>)}
        {rows.map((r, i) => i % every === 0 && <text key={i} x={x(i)} y={H - 6} textAnchor={i === 0 ? "start" : "middle"} fontSize="12" fill="#55686c">{day(r.day).replace(/ \d{4}$/, "")}</text>)}
        {at !== null && <line x1={x(at)} x2={x(at)} y1={T} y2={H - B} stroke="#8fa3a5" />}
        {series.filter((s) => s.fill).map((s) => <g key={s.key}><defs><linearGradient id={`fill-${s.key}`} x1="0" y1="0" x2="0" y2="1"><stop offset="0" stopColor={s.color} stopOpacity=".28" /><stop offset="1" stopColor={s.color} stopOpacity="0" /></linearGradient></defs><polygon fill={`url(#fill-${s.key})`} points={`${x(0)},${y(0)} ${rows.map((r, i) => `${x(i)},${y(Number(r[s.key]))}`).join(" ")} ${x(rows.length - 1)},${y(0)}`} /></g>)}
        {series.map((s) => <polyline key={s.key} fill="none" stroke={s.color} strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" points={rows.map((r, i) => `${x(i)},${y(Number(r[s.key]))}`).join(" ")} />)}
        {at !== null && series.map((s) => <circle key={s.key} cx={x(at)} cy={y(Number(rows[at][s.key]))} r="4.5" fill={s.color} stroke="#fff" strokeWidth="2" />)}
      </svg>
      {at !== null && <div className="tip" style={at > rows.length / 2 ? { right: `${100 - (x(at) / W) * 100 + 1.5}%` } : { left: `${(x(at) / W) * 100 + 1.5}%` }}><b>{day(rows[at].day)}</b>{series.map((s) => <div key={s.key}><i style={{ display: "inline-block", width: 9, height: 9, borderRadius: 2, background: s.color, marginRight: 6 }} />{s.name}: {num(rows[at][s.key])}</div>)}</div>}
    </div>}
  </div>;
}

/** The shape of a series without axes, for a small tile. The number beside it carries the value. */
export function Spark({ values, color = "#0c6470" }: { values: number[]; color?: string }) {
  if (values.length < 2 || !values.some((v) => v > 0)) return null;
  const top = Math.max(...values); const p = values.map((v, i) => `${(i * 200) / (values.length - 1)},${40 - (v / top) * 32}`);
  return <svg viewBox="0 0 200 44" preserveAspectRatio="none" aria-hidden><polygon points={`0,44 ${p.join(" ")} 200,44`} fill={color} opacity=".12" /><polyline points={p.join(" ")} fill="none" stroke={color} strokeWidth="2" strokeLinejoin="round" vectorEffect="non-scaling-stroke" /></svg>;
}
