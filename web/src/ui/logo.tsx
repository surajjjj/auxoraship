import Link from "next/link";

/** A parcel seen from its corner, with the tape running forward as an arrow. */
export const Mark = ({ size = 28 }: { size?: number }) => <svg width={size} height={size} viewBox="0 0 32 32" aria-hidden><path d="M16 2 29 9v14l-13 7L3 23V9z" fill="#f2541b" /><path d="M16 16 29 9v14l-13 7z" fill="#b93a0a" /><path d="M16 2 29 9l-13 7L3 9z" fill="#ff8a5c" /><path d="M9.500 5.500 22.500 12.500v6l-3-1.900-2.200 1.200v-4.400L6.300 7.200z" fill="#fff" /></svg>;
export const Logo = ({ href = "/overview" }: { href?: string }) => <Link href={href} className="brand"><Mark /><span>Auxoraship</span></Link>;
