import { useEffect, useState } from "react";
import { ApiError } from "@/lib/api";

export type Load<T> =
  | { kind: "loading" }
  | { kind: "done"; data: T }
  | { kind: "error"; error: ApiError };

/** `key` mengenali permintaan; hasil milik key lain dianggap masih memuat. */
export function useLoad<T>(key: string, load: () => Promise<T>) {
  const [attempt, setAttempt] = useState(0);
  const current = `${key}#${attempt}`;
  const [result, setResult] = useState<{ key: string; state: Load<T> } | null>(null);

  useEffect(() => {
    let active = true;
    load().then(
      (data) => active && setResult({ key: current, state: { kind: "done", data } }),
      (error: ApiError) =>
        active && setResult({ key: current, state: { kind: "error", error } }),
    );
    return () => {
      active = false;
    };
    // `load` dibuat ulang setiap render; `current` sudah mewakili isinya.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [current]);

  const state: Load<T> = result?.key === current ? result.state : { kind: "loading" };
  return { state, retry: () => setAttempt((n) => n + 1) };
}
