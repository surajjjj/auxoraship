import { redirect } from "next/navigation";

/** Webhooks moved to Settings. */
export default function Page() {
  redirect("/settings?tab=webhooks");
}
