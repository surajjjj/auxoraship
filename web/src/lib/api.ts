"use client";

import { useCallback, useEffect, useRef, useState } from "react";

/* eslint-disable @typescript-eslint/no-explicit-any */
export type Row = Record<string, any>;
export type Page<T = Row> = { data: T[]; page: { next_cursor?: string; has_more: boolean; total?: number } };

export class ApiError extends Error {
  constructor(public status: number, public code: string, message: string, public errors: { field: string; message: string }[] = []) {
    super(message);
  }
}

const cookie = (n: string) => decodeURIComponent(document.cookie.split("; ").find((c) => c.startsWith(n + "="))?.slice(n.length + 1) ?? "");

async function send(url: string, method: string, body: unknown, again: boolean): Promise<any> {
  const write = method !== "GET";
  if (write && !cookie("XSRF-TOKEN")) await fetch("/panel/csrf", { cache: "no-store" });
  const isForm = body instanceof FormData;
  let r: Response;
  try {
    r = await fetch(url, {
      method, cache: "no-store", credentials: "same-origin",
      headers: { Accept: "application/json", ...(isForm || body === undefined ? {} : { "Content-Type": "application/json" }), ...(write ? { "X-XSRF-TOKEN": cookie("XSRF-TOKEN") } : {}) },
      body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, "offline", "The server cannot be reached. Check your connection and try again.");
  }
  if (r.status === 419 && again) {
    await fetch("/panel/csrf", { cache: "no-store" });
    return send(url, method, body, false);
  }
  const text = await r.text();
  let j: any = null;
  try {
    j = text ? JSON.parse(text) : null;
  } catch {
    if (r.ok) throw new ApiError(r.status, "bad_answer", "The server gave an answer that could not be read.");
  }
  if (!r.ok) throw new ApiError(r.status, j?.code ?? "error", j?.detail || j?.title || `The server answered with an error (${r.status}).`, j?.errors ?? []);
  return j;
}

const CHANGED = "ax:changed";
/** Tells every open list and record to load again. */
export const changed = () => window.dispatchEvent(new Event(CHANGED));

/** Panel API call. After a change, open lists refresh by themselves; use `quiet` for calls that change nothing. */
export async function api<T = any>(path: string, method = "GET", body?: unknown, quiet = false): Promise<T> {
  try {
    const out = await send(path.startsWith("/") ? path : `/panel/v1/${path}`, method, body, true);
    if (method !== "GET" && !quiet) changed();
    return out;
  } catch (e) {
    if (e instanceof ApiError && !path.startsWith("/")) {
      const here = location.pathname + location.search;
      if (e.status === 401) location.assign("/login?next=" + encodeURIComponent(here));
      if (e.code === "choose_company") location.assign("/companies?next=" + encodeURIComponent(here));
      if (e.code === "mfa_required" && !location.pathname.startsWith("/security")) location.assign("/security");
    }
    throw e;
  }
}

export const qs = (o: Row) => {
  const p = new URLSearchParams();
  for (const [k, v] of Object.entries(o)) if (v !== undefined && v !== null && v !== "") p.set(k, String(v));
  const s = p.toString();
  return s ? "?" + s : "";
};

export type Loaded<T> = { data: T | null; error: ApiError | null; loading: boolean; reload: () => void };

/** Loads a path, keeps the old data while it loads again, and follows changes made elsewhere on the page. */
export function useGet<T = any>(path: string | null, every?: number): Loaded<T> {
  const [s, set] = useState<{ path: string | null; data: T | null; error: ApiError | null; loading: boolean }>({ path: null, data: null, error: null, loading: true });
  const n = useRef(0);
  const load = useCallback(async () => {
    if (!path) return;
    const me = ++n.current;
    set((o) => ({ ...o, loading: true }));
    try {
      const data = await api<T>(path);
      if (me === n.current) set({ path, data, error: null, loading: false });
    } catch (e) {
      if (me === n.current) set((o) => ({ path, data: o.path === path ? o.data : null, error: e as ApiError, loading: false }));
    }
  }, [path]);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
    let t: ReturnType<typeof setTimeout>;
    const soon = () => { clearTimeout(t); t = setTimeout(load, 60); };
    window.addEventListener(CHANGED, soon);
    return () => { window.removeEventListener(CHANGED, soon); clearTimeout(t); n.current++; };
  }, [load]);
  useEffect(() => {
    if (!every) return;
    const t = setInterval(() => { if (!document.hidden) void load(); }, every);
    return () => clearInterval(t);
  }, [every, load]);
  // Data of another path must never be shown as if it belonged to this one.
  const same = s.path === path;
  return { data: same ? s.data : null, error: same ? s.error : null, loading: s.loading || !same, reload: load };
}
