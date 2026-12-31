import Link from "next/link";

export const Logo = ({ href = "/overview" }: { href?: string }) => <Link href={href} className="brand"><svg width="22" height="20" viewBox="0 0 22 20" aria-hidden><path d="M3 17L11 3l8 14-8-4z" /></svg>Auxoraship</Link>;
