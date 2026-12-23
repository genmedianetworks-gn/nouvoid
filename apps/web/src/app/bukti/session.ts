import { useSyncExternalStore } from "react";

// Token asli ada di cookie HttpOnly milik /api/proxy. Di sini hanya penanda "sudah masuk".
const KEY = "nouvoid.sesi";
const listeners = new Set<() => void>();

function subscribe(listener: () => void) {
  listeners.add(listener);
  // Tab lain masuk atau keluar: cookie dipakai bersama, jadi penandanya ikut.
  window.addEventListener("storage", listener);
  return () => {
    listeners.delete(listener);
    window.removeEventListener("storage", listener);
  };
}

export function setToken(token: string | null) {
  if (token) localStorage.setItem(KEY, token);
  else {
    localStorage.removeItem(KEY);
    void fetch("/api/proxy/session", { method: "DELETE" }).catch(() => {});
  }
  listeners.forEach((listener) => listener());
}

export function useToken() {
  return useSyncExternalStore(
    subscribe,
    () => localStorage.getItem(KEY),
    () => null,
  );
}
