import { ActivityIndicator, Text, View } from 'react-native';

import { api } from './api';
import { useFetch } from './Events';
import { Failed } from './Forum';
import { Button, Card, styles } from './ui';

type Appeal = {
  id: number;
  status: 'diajukan' | 'dikabulkan' | 'ditolak';
  review_note: string | null;
  restoration: string | null;
  decision: { subject_label: string; organization: { name: string } };
};

const STATUS = { diajukan: 'Menunggu peninjau', dikabulkan: 'Dikabulkan', ditolak: 'Ditolak' };

export function Appeals({ token }: { token: string }) {
  const list = useFetch(() => api<{ data: Appeal[] }>('/me/appeals', { token }), 'appeals');

  return (
    <Card title="Status banding saya">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Anda belum pernah mengajukan banding.</Text>
      ) : (
        list.data.data.map((a) => (
          <View key={a.id}>
            <Text style={styles.subheading}>{a.decision.subject_label}</Text>
            <Text style={styles.muted}>
              {a.decision.organization.name} · {STATUS[a.status]}
            </Text>
            {a.review_note && <Text style={styles.text}>Catatan peninjau: {a.review_note}</Text>}
            {a.restoration && <Text style={styles.text}>Pemulihan hak: {a.restoration}</Text>}
          </View>
        ))
      )}
      <Button secondary label="Muat ulang banding" onPress={list.reload} />
    </Card>
  );
}
