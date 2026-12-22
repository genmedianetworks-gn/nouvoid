"use client";

import { useCallback, useEffect, useState } from "react";
import { fetchHealth, type Health } from "@/lib/health";

type State = { kind: "loading" } | { kind: "done"; health: Health } | { kind: "error" };

export function ApiStatus() {
  const [state, setState] = useState<State>({ kind: "loading" });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;
    fetchHealth().then(
      (health) => active && setState({ kind: "done", health }),
      () => active && setState({ kind: "error" }),
    );
    return () => {
      active = false;
    };
  }, [attempt]);

  const retry = useCallback(() => {
    setState({ kind: "loading" });
    setAttempt((n) => n + 1);
  }, []);

  return (
    <section aria-live="polite">
      {state.kind === "loading" && <p>Memeriksa koneksi API…</p>}
      {state.kind === "error" && <p role="alert">Gagal terhubung ke API.</p>}
      {state.kind === "done" && (
        <>
          <p>{state.health.status === "ok" ? "API terhubung." : "API bermasalah."}</p>
          <ul style={{ margin: "8px 0 0 20px" }}>
            <li>Database: {state.health.checks.database}</li>
            <li>Redis: {state.health.checks.redis}</li>
          </ul>
        </>
      )}
      <button
        type="button"
        onClick={retry}
        disabled={state.kind === "loading"}
        style={{ marginTop: 16, padding: "10px 16px" }}
      >
        Periksa lagi
      </button>
    </section>
  );
}
