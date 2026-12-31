"use client";

import { createContext, useContext } from "react";
import type { Row } from "./api";

export type Me = { user: Row; company: { id: string; name: string; currency: string; timezone: string }; scopes: string[]; roles: string[]; must_enable_mfa: boolean; unread: number; wallet_on: boolean; test_courier_enabled: boolean };
export const MeContext = createContext<Me | null>(null);
export function useMe() {
  const me = useContext(MeContext)!;
  return { ...me, can: (s: string) => me.scopes.includes(s) };
}
