import { ActivityIndicator, Text, View } from 'react-native';

import { api } from './api';
import { useFetch } from './Events';
import type { EventDetail } from './event-api';
import { Failed } from './Forum';
import { rupiah } from './finance';
import { Button, styles } from './ui';

type Prizes = {
  data: {
    id: number;
    name: string;
    quantity: number;
    source_name: string | null;
    estimated_value: number | null;
    status: string;
    winners: { unit_no: number; outcome: string; name: string }[];
  }[];
};

const STATUS: Record<string, string> = { siap: 'Belum diundi', sudah_diundi: 'Sudah diundi', diterima: 'Diterima', gugur: 'Gugur' };

/** Daftar hadiah dan pemenang. Undian dijalankan panitia di web; nama disamarkan oleh server. */
export function Doorprize({ token, event }: { token: string | null; event: EventDetail }) {
  const list = useFetch(() => api<Prizes>(`/events/${event.id}/prizes`, { token: token ?? undefined }), `prizes-${event.id}`);

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Doorprize</Text>
      {list.error && <Failed message={list.error} retry={list.reload} />}
      {!list.data ? (
        !list.error && <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.muted}>Belum ada hadiah.</Text>
      ) : (
        <>
          <Text style={styles.muted}>Hanya peserta yang sudah check-in yang ikut diundi.</Text>
          {list.data.data.map((prize) => (
            <View key={prize.id}>
              <Text style={styles.text}>
                {prize.name} × {prize.quantity} · {STATUS[prize.status]}
              </Text>
              {(prize.source_name || prize.estimated_value !== null) && (
                <Text style={styles.muted}>
                  {[prize.source_name && `dari ${prize.source_name}`, prize.estimated_value !== null && `taksiran ${rupiah(prize.estimated_value)}`]
                    .filter(Boolean)
                    .join(' · ')}
                </Text>
              )}
              {prize.winners.map((winner) => (
                <Text key={winner.unit_no} style={styles.text}>
                  Pemenang: {winner.name}
                  {winner.outcome === 'menunggu' && ' (menunggu di lokasi)'}
                </Text>
              ))}
            </View>
          ))}
          <Button secondary label="Muat ulang pemenang" onPress={list.reload} />
        </>
      )}
    </View>
  );
}
