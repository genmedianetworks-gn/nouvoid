"use client";

import Link from "next/link";
import { api, type Organization } from "@/lib/api";
import { ELECTION_STATUS, jam, keWib, type Election } from "@/lib/elections";
import type { Grant } from "@/lib/governance";
import { Card, Loaded, LoginForm } from "../bukti/proof";
import { useToken } from "../bukti/session";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { ElectionForm } from "./form";

export function Elections() {
  const token = useToken();

  return (
    <main className={styles.page}>
      <h1 className={styles.title}>Pemilihan pengurus</h1>
      <p className={styles.subnav}>
        <Link href="/kepengurusan">Kepengurusan</Link>  <Link href="/keputusan">Keputusan dan banding</Link>
      </p>
      {token ? (
        <SignedIn key={token} token={token} />
      ) : (
        <Card title="Status login">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

function SignedIn({ token }: { token: string }) {
  const lists = useLoad("elections", async () => {
    const [elections, grants] = await Promise.all([
      api<{ data: Election[] }>("/elections", { token }),
      api<{ data: Grant[] }>("/me/permissions", { token }),
    ]);
    const organizer = grants.data.flatMap((g) => g.permissions.filter((p) => p.code === "elections.organize"));
    // Dewan pengawas membuat munas; ketua pusat membuat musda.
    const targets: Organization[] = [];
    for (const type of [
      organizer.some((p) => p.scope === "sendiri") ? "nasional" : null,
      organizer.some((p) => p.scope === "anak") ? "regional" : null,
    ]) {
      if (type) targets.push(...(await api<{ data: Organization[] }>(`/organizations?type=${type}&per_page=100`)).data);
    }

    return { elections: elections.data, targets };
  });

  return (
    <Loaded {...lists}>
      {({ elections, targets }) => (
        <>
          <Card title="Daftar pemilihan">
            {elections.length === 0 && <p>Belum ada pemilihan yang bisa Anda lihat.</p>}
            <ul className={styles.list}>
              {elections.map((e) => (
                <li key={e.id}>
                  <Link href={`/pemilihan/${e.id}`}>
                    <strong>
                      {e.forum === "munas" ? "Munas" : "Musda"} {e.organization.name}
                    </strong>
                  </Link>
                  <span className={styles.muted}>
                    {ELECTION_STATUS[e.status]} · periode {e.target_term.name}
                    {e.previous_election_id !== null && " · lanjutan"}
                    {e.on_hold && " · dihentikan sementara"}
                  </span>
                  <span className={styles.muted}>Pemungutan {jam(e.voting_starts_at)}</span>
                </li>
              ))}
            </ul>
          </Card>
          {targets.length > 0 && <Create token={token} targets={targets} done={lists.retry} />}
        </>
      )}
    </Loaded>
  );
}

function Create({ token, targets, done }: { token: string; targets: Organization[]; done: () => void }) {
  return (
    <Card title="Buat pemilihan">
      {targets.map((o) => (
        <ElectionForm
          key={o.id}
          title={o.name}
          token={token}
          path={`/organizations/${o.id}/elections`}
          submit="Buat"
          done={done}
          build={(f) => ({
            target_term: { name: f.get("name"), starts_on: f.get("starts_on"), ends_on: f.get("ends_on") },
            registration_opens_at: keWib(f.get("registration_opens_at")),
            registration_closes_at: keWib(f.get("registration_closes_at")),
            voting_starts_at: keWib(f.get("voting_starts_at")),
            voting_ends_at: keWib(f.get("voting_ends_at")),
          })}
        >
          <label>Nama periode tujuan<input name="name" required /></label>
          <label>Periode mulai<input name="starts_on" type="date" required /></label>
          <label>Periode selesai<input name="ends_on" type="date" required /></label>
          <label>Pendaftaran dibuka (WIB)<input name="registration_opens_at" type="datetime-local" required /></label>
          <label>Pendaftaran ditutup (WIB)<input name="registration_closes_at" type="datetime-local" required /></label>
          <label>Pemungutan mulai (WIB)<input name="voting_starts_at" type="datetime-local" required /></label>
          <label>Pemungutan selesai (WIB)<input name="voting_ends_at" type="datetime-local" required /></label>
        </ElectionForm>
      ))}
    </Card>
  );
}
