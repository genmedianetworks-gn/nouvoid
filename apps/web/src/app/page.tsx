import { ApiStatus } from "./api-status";

export default function Page() {
  return (
    <main style={{ maxWidth: 480, margin: "0 auto", padding: 24 }}>
      <h1 style={{ fontSize: 20, marginBottom: 16 }}>Status sistem</h1>
      <ApiStatus />
    </main>
  );
}
