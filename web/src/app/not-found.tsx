import Link from "next/link";

export default function NotFound() {
  return <div className="auth"><div className="empty"><b>This page does not exist</b><Link href="/overview">Go to the panel</Link></div></div>;
}
