import type { Metadata, Viewport } from "next";
import "@fontsource-variable/hanken-grotesk/wght.css";
import "@fontsource-variable/anek-latin/standard.css";
import "@fontsource/ibm-plex-mono/400.css";
import "./globals.css";

export const metadata: Metadata = { title: "Auxoraship", description: "Shipping for your whole store: orders, couriers, tracking and money in one panel.", robots: { index: false, follow: false } };
export const viewport: Viewport = { width: "device-width", initialScale: 1, themeColor: "#07323b" };

export default function RootLayout({ children }: { children: React.ReactNode }) {
  return <html lang="en"><body>{children}</body></html>;
}
