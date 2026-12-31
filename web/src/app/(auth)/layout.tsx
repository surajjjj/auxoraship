import { Suspense } from "react";
import { Dialogs } from "@/ui/kit";

export default function AuthLayout({ children }: { children: React.ReactNode }) {
  return <div className="auth"><Suspense>{children}</Suspense><Dialogs /></div>;
}
