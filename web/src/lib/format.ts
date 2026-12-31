let zone = "Asia/Kolkata";
export const setZone = (z: string) => { zone = z; };
type V = string | number | null | undefined;

const parse = (v: string) => {
  if (/^\d{4}-\d\d-\d\d$/.test(v)) return new Date(v + "T00:00:00Z");
  const s = v.replace(" ", "T");
  return new Date(/([zZ]|[+-]\d\d(:?\d\d)?)$/.test(s) ? s.replace(/([+-]\d\d)$/, "$1:00") : s + "Z");
};
/** 1050 paise becomes ₹10.50 */
export const money = (minor: V, currency = "INR") => minor === null || minor === undefined || minor === "" ? "–"
  : new Intl.NumberFormat("en-IN", { style: "currency", currency, minimumFractionDigits: Number(minor) % 100 ? 2 : 0, maximumFractionDigits: 2 }).format(Number(minor) / 100);
export const num = (v: V) => v === null || v === undefined || v === "" ? "–" : new Intl.NumberFormat("en-IN", { maximumFractionDigits: 2 }).format(Number(v));
export const pct = (v: V) => v === null || v === undefined ? "–" : `${(Number(v) * 100).toFixed(Number(v) * 100 % 1 ? 1 : 0)}%`;
export const day = (v: V) => !v ? "–" : new Intl.DateTimeFormat("en-IN", { day: "numeric", month: "short", year: "numeric", timeZone: /^\d{4}-\d\d-\d\d(T00:00:00\.?0*Z?)?$/.test(String(v)) ? "UTC" : zone }).format(parse(String(v)));
export const time = (v: V) => !v ? "–" : new Intl.DateTimeFormat("en-IN", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit", hour12: false, timeZone: zone }).format(parse(String(v)));
export const today = (plus = 0) => new Intl.DateTimeFormat("en-CA", { timeZone: zone }).format(new Date(Date.now() + plus * 864e5));
export const kg = (g: V) => g === null || g === undefined ? "–" : Number(g) >= 1000 ? `${num(Number(g) / 1000)} kg` : `${g} g`;
export const box = (p: { length_mm?: number | null; width_mm?: number | null; height_mm?: number | null }) => p.length_mm ? `${p.length_mm / 10} × ${(p.width_mm ?? 0) / 10} × ${(p.height_mm ?? 0) / 10} cm` : "–";
export const words = (s: V) => { const t = String(s ?? "").replace(/[_.]/g, " "); return t.charAt(0).toUpperCase() + t.slice(1); };
export const late = (v: V) => !!v && parse(String(v)).getTime() < Date.now();

type Tone = "ok" | "warn" | "bad" | "mute" | "info";
const TONES: Record<Tone, string> = {
  ok: "delivered completed active matched processed accepted won paid succeeded supported confirmed received restocked fulfilled closed approved resolved published live explained handed_over ready quoted passed match registered read",
  warn: "on_hold ndr booking_unknown retrying pending awaiting_customer partly_matched partly_failed partial partly_accepted short excess mismatch low_stock cancel_requested rto_initiated rto_in_transit requested open disputed warning medium waiting missed beta manual trial past_due unmatched duplicate",
  bad: "booking_failed failed error rejected lost damaged dead rto_delivered invalid not_serviceable suspended revoked converted_to_rto high unknown not_available missing",
  info: "new booked booking processing picked_up in_transit out_for_delivery pickup_scheduled running queued sent pickup_booked submitted imported matching assigned inspected action_sent validating importing delivering verified",
  mute: "",
};
const tones = new Map<string, Tone>(Object.entries(TONES).flatMap(([t, s]) => s.split(" ").filter(Boolean).map((k) => [k, t as Tone])));
export const tone = (s: V): Tone => tones.get(String(s)) ?? "mute";
const NAMES: Record<string, string> = {
  ndr: "Not delivered (NDR)", booking_unknown: "Booking not confirmed", rto_initiated: "Coming back (RTO)", rto_in_transit: "RTO on the way", rto_delivered: "RTO received", cancel_requested: "Cancel asked",
  beta: "Ready, needs your key", planned: "Not available yet", cod: "COD", prepaid: "Prepaid", partial_cod: "Part COD", converted_to_rto: "Became RTO", unverified: "Not verified", supported: "Works", partial: "Partly", manual: "By hand", not_available: "Not available",
  cod_fraud: "COD fraud signals", rto_risk: "RTO risk", address_anomaly: "Address problem", cost_anomaly: "Cost problem", delay: "Delay", courier_recommendation: "Courier advice", live: "Live", unsupported: "Courier cannot do this", irn: "IRN", customs: "Customs invoice", INT: "Abroad", sms: "SMS", whatsapp: "WhatsApp",
};
export const label = (s: V) => NAMES[String(s)] ?? words(s);

const CODES = "AD AE AF AG AI AL AM AO AR AT AU AW AZ BA BB BD BE BF BG BH BI BJ BM BN BO BR BS BT BW BY BZ CA CD CF CG CH CI CL CM CN CO CR CU CV CY CZ DE DJ DK DM DO DZ EC EE EG ER ES ET FI FJ FR GA GB GD GE GH GI GM GN GQ GR GT GW GY HK HN HR HT HU ID IE IL IN IQ IR IS IT JM JO JP KE KG KH KM KN KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MG MK ML MM MN MO MR MT MU MV MW MX MY MZ NA NE NG NI NL NO NP NZ OM PA PE PG PH PK PL PT PY QA RO RS RU RW SA SB SC SD SE SG SI SK SL SM SN SO SR SS ST SV SY SZ TC TD TG TH TJ TL TM TN TO TR TT TW TZ UA UG US UY UZ VA VC VE VG VN VU WS YE ZA ZM ZW".split(" ");
const names = new Intl.DisplayNames(["en"], { type: "region" });
export const country = (c: V) => { try { return c ? names.of(String(c)) ?? String(c) : ""; } catch { return String(c); } };
export const countries = CODES.map((c) => [c, country(c)] as [string, string]).sort((a, b) => a[0] === "IN" ? -1 : b[0] === "IN" ? 1 : a[1].localeCompare(b[1]));
