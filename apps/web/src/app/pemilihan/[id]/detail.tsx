"use client";

import Link from "next/link";
import { api, ApiError } from "@/lib/api";
import {
  ELECTION_STATUS, jam, keWib, POSITION_STATE, SCREENING,
  type Candidate, type Election, type Handover, type Results, type Voters,
} from "@/lib/elections";
import { Card, Loaded, LoginForm } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import styles from "../../bukti/proof.module.css";
import { Action } from "../../kepengurusan/actions";
import { ElectionForm } from "../form";

export function Detail({ id }: { id: string }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <p>
        <Link href="/pemilihan">Semua pemilihan</Link>
      </p>
      {token ? (
        <SignedIn key={token} id={id} token={token} />
      ) : (
        <Card title="Status login">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </main>
  );
}

type Data = {
  election: Election;
  candidates: Candidate[];
  voters: Voters;
  handovers: Handover[];
  results: Results | null;
};

function SignedIn({ id, token }: { id: string; token: string }) {
  const page = useLoad<Data>(`election-${id}`, async () => {
    const [election, candidates, voters, handovers, results] = await Promise.all([
      api<{ data: Election }>(`/elections/${id}`, { token }),
      api<{ data: Candidate[] }>(`/elections/${id}/candidates`, { token }),
      api<Voters>(`/elections/${id}/voters`, { token }),
      api<{ data: Handover[] }>(`/elections/${id}/handovers`, { token }),
      api<{ data: Results }>(`/elections/${id}/results`, { token }).then(
        (r) => r.data,
        (e: ApiError) => {
          if (e.code === "results_sealed") return null;
          throw e;
        },
      ),
    ]);

    return { election: election.data, candidates: candidates.data, voters, handovers: handovers.data, results };
  });

  return (
    <Loaded {...page}>
      {(data) => <Sections {...data} token={token} done={page.retry} />}
    </Loaded>
  );
}

type Props = Data & { token: string; done: () => void };

function Sections(props: Props) {
  const { election: e, token, done } = props;
  const base = `/elections/${e.id}`;

  return (
    <>
      <h1 className={styles.title}>
        {e.forum === "munas" ? "Munas" : "Musda"} {e.organization.name}
      </h1>
      <Card title={ELECTION_STATUS[e.status]}>
        {e.on_hold && <p role="status">Dihentikan sementara sampai munas disahkan.</p>}
        <p>Periode tujuan {e.target_term.name}</p>
        <span className={styles.muted}>
          Pendaftaran {jam(e.registration_opens_at)} sampai {jam(e.registration_closes_at)}
        </span>
        <span className={styles.muted}>
          Pemungutan {jam(e.voting_starts_at)} sampai {jam(e.voting_ends_at)}
        </span>
        {e.voter_count !== null && <span className={styles.muted}>Pemilih: {e.voter_count} chapter</span>}
        {e.voted_count !== null && <span className={styles.muted}>Sudah memberi suara: {e.voted_count} chapter</span>}
        {e.dispute_closes_at && <span className={styles.muted}>Masa sanggah sampai {jam(e.dispute_closes_at)}</span>}
        <ul className={styles.list}>
          {e.positions.map((p) => (
            <li key={p.id}>
              <strong>{p.position.name}</strong>
              {p.state && (
                <span className={styles.muted}>
                  {POSITION_STATE[p.state]}
                  {p.winner && `: ${p.winner.name} (${p.method === "mufakat" ? "mufakat" : "suara terbanyak"})`}
                </span>
              )}
              {p.consensus_note && <span className={styles.muted}>Mufakat: {p.consensus_note}</span>}
            </li>
          ))}
        </ul>
        {e.previous_election_id && <Link href={`/pemilihan/${e.previous_election_id}`}>Pemilihan sebelumnya</Link>}
        {e.follow_up_ids.filter((f) => f !== e.id).map((f) => (
          <Link key={f} href={`/pemilihan/${f}`}>Pemilihan lanjutan</Link>
        ))}
        {e.can_open_registration && <Action label="Buka pendaftaran" token={token} path={`${base}/open-registration`} done={done} />}
        {e.can_open_voting && <Action label="Buka pemungutan suara" token={token} path={`${base}/open-voting`} done={done} />}
        {e.can_close_voting && <Action label="Tutup pemungutan suara" token={token} path={`${base}/close-voting`} done={done} />}
        {e.can_ratify && <Action label="Sahkan hasil" token={token} path={`${base}/ratify`} done={done} />}
        {e.can_resume && <Resume {...props} />}
      </Card>
      <Committee {...props} />
      <Candidates {...props} />
      <VoterList {...props} />
      <ResultSection {...props} />
      <Minutes {...props} />
      <HandoverSection {...props} />
      {e.dispute_closes_at && (
        <Card title="Sanggah">
          <p>Pemilih tercatat dan calon mengajukan sengketa hasil sebagai banding.</p>
          <Link href="/keputusan">Buka keputusan dan banding</Link>
        </Card>
      )}
    </>
  );
}

function Resume({ election: e, token, done }: Props) {
  return (
    <ElectionForm
      title="Lanjutkan musda"
      token={token}
      path={`/elections/${e.id}/resume`}
      submit="Lanjutkan"
      done={done}
      build={(f) => ({ registration_closes_at: keWib(f.get("registration")), voting_ends_at: keWib(f.get("voting")) })}
    >
      {e.status !== "voting" && e.status !== "selesai" && <label>Pendaftaran ditutup (WIB)<input name="registration" type="datetime-local" required /></label>}
      {e.status === "voting" && <label>Pemungutan selesai (WIB)<input name="voting" type="datetime-local" required /></label>}
    </ElectionForm>
  );
}

function Committee({ election: e, token, done }: Props) {
  return (
    <Card title="Panitia">
      {e.committee.length === 0 && <p>Belum dibentuk.</p>}
      <ul className={styles.list}>
        {e.committee.map((m) => (
          <li key={`${m.role}-${m.name}`}>
            {m.name}
            <span className={styles.muted}>{m.role}</span>
          </li>
        ))}
      </ul>
      {e.can_form_committee && (
        <ElectionForm
          title="Bentuk atau ganti panitia"
          token={token}
          path={`/elections/${e.id}/committee`}
          submit="Simpan"
          done={done}
          build={(f) => ({
            sk_document_id: Number(f.get("sk")),
            members: ["ketua", "bendahara", "sekretaris", "anggota"].flatMap((role) =>
              String(f.get(role) ?? "").split(",").map((n) => n.trim()).filter(Boolean).map((member_number) => ({ member_number, role })),
            ),
          })}
        >
          <label>Nomor anggota ketua<input name="ketua" required /></label>
          <label>Nomor anggota bendahara<input name="bendahara" /></label>
          <label>Nomor anggota sekretaris<input name="sekretaris" /></label>
          <label>Anggota lain (pisahkan koma)<input name="anggota" /></label>
          <label>ID dokumen SK yang berlaku<input name="sk" type="number" required /></label>
        </ElectionForm>
      )}
    </Card>
  );
}

function Candidates({ election: e, candidates, token, done }: Props) {
  return (
    <Card title="Kandidat">
      {candidates.length === 0 && <p>Belum ada kandidat.</p>}
      <ul className={styles.list}>
        {candidates.map((c) => (
          <li key={c.id}>
            <strong>{c.name}</strong>
            <span className={styles.muted}>
              {c.position.name} · {c.chapter.name} · {SCREENING[c.screening_status]} · {c.consent === "menunggu" ? "belum menyatakan bersedia" : c.consent}
            </span>
            <span className={styles.muted}>Visi: {c.vision}</span>
            <span className={styles.muted}>Misi: {c.mission}</span>
            {c.screening_note && <span className={styles.muted}>Catatan: {c.screening_note}</span>}
            {c.can_consent && (
              <>
                <Action label="Saya bersedia" token={token} path={`/candidates/${c.id}/consent`} body={{ decision: "bersedia" }} done={done} />
                <Action label="Saya menolak" token={token} path={`/candidates/${c.id}/consent`} body={{ decision: "menolak" }} done={done} />
              </>
            )}
            {c.can_screen && (
              <>
                <Action label="Loloskan" token={token} path={`/candidates/${c.id}/screen`} body={{ decision: "lolos" }} done={done} />
                <Action label="Tidak lolos" token={token} path={`/candidates/${c.id}/screen`} body={{ decision: "tidak_lolos" }} ask={{ name: "reason", label: "Alasan" }} done={done} />
              </>
            )}
            {e.can_vote && c.screening_status === "lolos" && c.status !== "calon_tunggal" && !e.sudah_memilih?.includes(c.position.id) && (
              <Action label={`Pilih ${c.name}`} token={token} path={`/elections/${e.id}/votes`} body={{ position_id: c.position.id, candidate_id: c.id }} done={done} />
            )}
          </li>
        ))}
      </ul>
      {e.sudah_memilih !== null && e.sudah_memilih.length > 0 && <p role="status">Suara chapter Anda sudah tercatat.</p>}
      {e.can_nominate && (
        <ElectionForm
          title="Masukkan kandidat"
          token={token}
          path={`/elections/${e.id}/candidates`}
          submit="Simpan"
          done={done}
          build={(f) => ({ ...Object.fromEntries(f), position_id: Number(f.get("position_id")) })}
        >
          <label>
            Jabatan
            <select name="position_id">
              {e.positions.map((p) => (
                <option key={p.id} value={p.position.id}>{p.position.name}</option>
              ))}
            </select>
          </label>
          <label>Nomor anggota<input name="member_number" required /></label>
          <label>Visi<input name="vision" required /></label>
          <label>Misi<input name="mission" required /></label>
        </ElectionForm>
      )}
    </Card>
  );
}

function VoterList({ election: e, voters }: Props) {
  if (e.voter_count === null) return null;

  return (
    <Card title="Daftar pemilih beku">
      <ul className={styles.list}>
        {voters.data.map((v) => (
          <li key={v.chapter.id}>
            {v.chapter.name}
            <span className={styles.muted}>Penyalur: {v.head_name}</span>
          </li>
        ))}
      </ul>
      {voters.meta.excluded.length > 0 && <h3>Tidak masuk daftar</h3>}
      <ul className={styles.list}>
        {voters.meta.excluded.map((x) => (
          <li key={x.chapter.id}>
            {x.chapter.name}
            <span className={styles.muted}>{x.reason}</span>
          </li>
        ))}
      </ul>
    </Card>
  );
}

function ResultSection({ election: e, results, token, done }: Props) {
  if (results === null) {
    return e.voter_count === null ? null : (
      <Card title="Hasil">
        <p>Hasil belum dibuka.</p>
      </Card>
    );
  }
  const base = `/elections/${e.id}`;
  const names = new Map(results.positions.flatMap((p) => p.candidates.map((c) => [c.candidate_id, c.name] as const)));
  const positions = new Map(results.positions.map((p) => [p.position.id, p.position.name]));

  return (
    <Card title="Hasil">
      {results.positions.map((p) => (
        <div key={p.id}>
          <h3>{p.position.name}</h3>
          <ul className={styles.list}>
            {p.candidates.map((c) => (
              <li key={c.candidate_id}>
                {c.name}: {c.votes} suara
                {e.can_settle && p.state === "menunggu_mufakat" && (
                  <Action label={`Mufakat: ${c.name}`} token={token} path={`${base}/consensus`} body={{ position_id: p.position.id, candidate_id: c.candidate_id }} ask={{ name: "note", label: "Isi mufakat" }} done={done} />
                )}
              </li>
            ))}
          </ul>
          {e.can_settle && p.state === "menunggu_mufakat" && (
            <Action label="Mufakat gagal" token={token} path={`${base}/consensus`} body={{ position_id: p.position.id, failed: true }} ask={{ name: "note", label: "Catatan" }} done={done} />
          )}
          {e.can_follow_up && (p.state === "mufakat_gagal" || p.state === "diulang") && (
            <ElectionForm
              title="Buat pemilihan lanjutan"
              token={token}
              path={`${base}/follow-up`}
              submit="Buat"
              done={done}
              build={(f) => ({
                position_id: p.position.id,
                registration_closes_at: keWib(f.get("closes")),
                voting_starts_at: keWib(f.get("starts")),
                voting_ends_at: keWib(f.get("ends")),
              })}
            >
              <label>Pendaftaran ditutup (WIB)<input name="closes" type="datetime-local" required /></label>
              <label>Pemungutan mulai (WIB)<input name="starts" type="datetime-local" required /></label>
              <label>Pemungutan selesai (WIB)<input name="ends" type="datetime-local" required /></label>
            </ElectionForm>
          )}
        </div>
      ))}
      {results.choices && (
        <>
          <h3>Pilihan per chapter</h3>
          <ul className={styles.list}>
            {results.choices.map((c) => (
              <li key={`${c.chapter.id}-${c.position_id}`}>
                {c.chapter.name}
                <span className={styles.muted}>
                  {positions.get(c.position_id)}: {names.get(c.candidate_id)}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}
    </Card>
  );
}

function Minutes({ election: e, token, done }: Props) {
  if (!e.minutes && !e.can_settle) return null;

  return (
    <Card title="Berita acara">
      {e.minutes && <p>{e.minutes}</p>}
      {e.can_settle && (
        <ElectionForm
          title="Tetapkan hasil"
          token={token}
          path={`/elections/${e.id}/finalize`}
          submit="Tetapkan"
          done={done}
          build={(f) => ({ minutes: f.get("minutes") })}
        >
          <label>Berita acara<textarea name="minutes" rows={5} required /></label>
        </ElectionForm>
      )}
    </Card>
  );
}

function HandoverSection({ election: e, handovers, token, done }: Props) {
  const type = e.can_handover_to_committee ? "ke_panitia" : e.can_handover_to_board ? "ke_pengurus_baru" : null;

  return (
    <Card title="Sertijab">
      {handovers.length === 0 && <p>Belum ada sertijab.</p>}
      <ul className={styles.list}>
        {handovers.map((h) => (
          <li key={h.id}>
            <strong>{h.type === "ke_panitia" ? "Ke panitia" : "Ke pengurus baru"}</strong>
            <span className={styles.muted}>
              {h.handed_on} · {h.from_name} kepada {h.to_name}
            </span>
            <span className={styles.muted}>{h.minutes}</span>
          </li>
        ))}
      </ul>
      {type && (
        <ElectionForm
          title={type === "ke_panitia" ? "Catat sertijab ke panitia" : "Catat sertijab ke pengurus baru"}
          token={token}
          path={`/elections/${e.id}/handovers`}
          submit="Catat"
          done={done}
          build={(f) => ({ ...Object.fromEntries(f), type })}
        >
          <label>Tanggal<input name="handed_on" type="date" required /></label>
          <label>Berita acara<textarea name="minutes" rows={4} required /></label>
        </ElectionForm>
      )}
    </Card>
  );
}
