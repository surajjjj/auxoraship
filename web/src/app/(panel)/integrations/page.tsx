import { redirect } from "next/navigation";

const TAB: Record<string, string> = { builder: "builder", stores: "sources" };

/** Connections moved to Settings. Old links and notifications still work. */
export default async function Page({ searchParams }: { searchParams: Promise<Record<string, string | undefined>> }) {
  const q = await searchParams;
  redirect(`/settings?tab=${TAB[q.tab ?? ""] ?? "connections"}${q.id ? `&id=${encodeURIComponent(q.id)}` : ""}`);
}
