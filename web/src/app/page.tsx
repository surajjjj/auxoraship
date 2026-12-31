import type { Metadata } from "next";
import { Landing } from "@/screens/landing";

export const metadata: Metadata = { title: "Auxoraship: all your orders and couriers in one panel" };

export default function Home() {
  return <Landing />;
}
