import { useState } from 'react';
import { ActivityIndicator, Text, View } from 'react-native';

import { api, ApiError } from './api';
import { useFetch } from './Events';
import { Failed } from './Forum';
import { Button, Card, styles } from './ui';

// Semua aturan ada di server; layar ini hanya mengikuti can_* dan isi balasannya.
type Election = {
  id: number;
  forum: 'munas' | 'musda';
  status: string;
  organization: { name: string };
  voting_starts_at: string;
  voting_ends_at: string;
  on_hold: boolean;
  positions: { id: number; position: { id: number; name: string }; winner: { name: string } | null }[];
  sudah_memilih: number[] | null;
  can_vote: boolean;
};

type Candidate = {
  id: number;
  position: { id: number; name: string };
  name: string;
  chapter: { name: string };
  vision: string;
  mission: string;
  status: string;
  screening_status: string;
  can_consent: boolean;
};

type Results = {
  positions: { id: number; position: { id: number; name: string }; candidates: { candidate_id: number; name: string; votes: number }[] }[];
  choices: { chapter: { id: number; name: string }; position_id: number; candidate_id: number }[] | null;
};

const STATUS: Record<string, string> = {
  draf: 'Draf',
  pendaftaran: 'Pendaftaran kandidat',
  voting: 'Pemungutan suara',
  selesai: 'Pemungutan ditutup',
  disahkan: 'Disahkan',
};

const jam = (iso: string) => `${iso.slice(0, 10)} ${iso.slice(11, 16)} WIB`;

export function Elections({ token }: { token: string }) {
  const list = useFetch(() => api<{ data: Election[] }>('/elections', { token }), 'elections');
  const [open, setOpen] = useState<number | null>(null);

  return (
    <Card title="Pemilihan pengurus">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada pemilihan yang bisa Anda lihat.</Text>
      ) : (
        list.data.data.map((e) => (
          <View key={e.id}>
            <Text style={styles.subheading}>
              {e.forum === 'munas' ? 'Munas' : 'Musda'} {e.organization.name}
            </Text>
            <Text style={styles.muted}>
              {STATUS[e.status]}
              {e.on_hold ? ' · dihentikan sementara' : ''}
            </Text>
            <Button secondary label={open === e.id ? 'Tutup detail' : 'Lihat detail'} onPress={() => setOpen(open === e.id ? null : e.id)} />
            {open === e.id && <Detail id={e.id} token={token} />}
          </View>
        ))
      )}
      <Button secondary label="Muat ulang pemilihan" onPress={list.reload} />
    </Card>
  );
}

function Detail({ id, token }: { id: number; token: string }) {
  const page = useFetch(async () => {
    const [election, candidates, results] = await Promise.all([
      api<{ data: Election }>(`/elections/${id}`, { token }),
      api<{ data: Candidate[] }>(`/elections/${id}/candidates`, { token }),
      api<{ data: Results }>(`/elections/${id}/results`, { token }).then(
        (r) => r.data,
        (e: ApiError) => {
          if (e.code === 'results_sealed') return null;
          throw e;
        },
      ),
    ]);

    return { election: election.data, candidates: candidates.data, results };
  }, `election-${id}`);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // Pilihan ditanyakan dua kali karena suara tidak bisa diganti.
  const [picked, setPicked] = useState<number | null>(null);

  async function send(path: string, body: unknown) {
    setBusy(true);
    setError(null);
    try {
      await api(path, { method: 'POST', token, body });
      page.reload();
    } catch (e) {
      setError((e as ApiError).message);
    }
    setPicked(null);
    setBusy(false);
  }

  if (page.error) return <Failed message={page.error} retry={page.reload} />;
  if (!page.data) return <ActivityIndicator />;
  const { election, candidates, results } = page.data;
  const name = (candidate: number) => candidates.find((c) => c.id === candidate)?.name;

  return (
    <View style={styles.stack}>
      <Text style={styles.muted}>
        Pemungutan {jam(election.voting_starts_at)} sampai {jam(election.voting_ends_at)}
      </Text>
      {election.positions.map((p) =>
        p.winner ? (
          <Text key={p.id} style={styles.text}>
            {p.position.name}: {p.winner.name}
          </Text>
        ) : null,
      )}

      <Text style={styles.subheading}>Kandidat</Text>
      {candidates.length === 0 && <Text style={styles.text}>Belum ada kandidat.</Text>}
      {candidates.map((c) => (
        <View key={c.id}>
          <Text style={styles.text}>{c.name}</Text>
          <Text style={styles.muted}>
            {c.position.name} · {c.chapter.name}
          </Text>
          <Text style={styles.muted}>Visi: {c.vision}</Text>
          <Text style={styles.muted}>Misi: {c.mission}</Text>
          {c.can_consent && (
            <>
              <Button label="Saya bersedia" disabled={busy} onPress={() => send(`/candidates/${c.id}/consent`, { decision: 'bersedia' })} />
              <Button label="Saya menolak" disabled={busy} onPress={() => send(`/candidates/${c.id}/consent`, { decision: 'menolak' })} />
            </>
          )}
          {election.can_vote && c.screening_status === 'lolos' && c.status !== 'calon_tunggal' && !election.sudah_memilih?.includes(c.position.id) && (
            <Button
              label={picked === c.id ? `Yakin pilih ${c.name}? Tidak bisa diganti` : `Pilih ${c.name}`}
              disabled={busy}
              onPress={() => (picked === c.id ? send(`/elections/${id}/votes`, { position_id: c.position.id, candidate_id: c.id }) : setPicked(c.id))}
            />
          )}
        </View>
      ))}
      {election.sudah_memilih && election.sudah_memilih.length > 0 && <Text style={styles.text}>Suara chapter Anda sudah tercatat.</Text>}
      {error && <Text style={styles.text}>{error}</Text>}

      <Text style={styles.subheading}>Hasil</Text>
      {!results ? (
        <Text style={styles.text}>Hasil belum dibuka.</Text>
      ) : (
        <>
          {results.positions.map((p) => (
            <View key={p.id}>
              <Text style={styles.text}>{p.position.name}</Text>
              {p.candidates.map((c) => (
                <Text key={c.candidate_id} style={styles.muted}>
                  {c.name}: {c.votes} suara
                </Text>
              ))}
            </View>
          ))}
          {results.choices?.map((c) => (
            <Text key={`${c.chapter.id}-${c.position_id}`} style={styles.muted}>
              {c.chapter.name} memilih {name(c.candidate_id)}
            </Text>
          ))}
        </>
      )}
      <Button secondary label="Muat ulang detail" onPress={page.reload} />
    </View>
  );
}
