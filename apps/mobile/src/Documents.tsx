import { useState } from 'react';
import { ActivityIndicator, Linking, Text, View } from 'react-native';

import { api, ApiError } from './api';
import { useFetch } from './Events';
import { Failed } from './Forum';
import { Button, Card, styles } from './ui';

type OrgDocument = {
  id: number;
  title: string;
  version: string;
  status: string;
  visibility: string;
  organization: { name: string };
};

/** Server menyaring dokumen sesuai visibilitas; tanpa login hanya yang publik. */
export function Documents({ token }: { token: string | null }) {
  const [failed, setFailed] = useState<string | null>(null);
  const list = useFetch(
    () => api<{ data: OrgDocument[] }>('/public/documents', { token: token ?? undefined }),
    'documents',
  );

  async function open(id: number) {
    setFailed(null);
    try {
      const { data } = await api<{ data: { url: string } }>(`/documents/${id}/url`, { token: token ?? undefined });
      await Linking.openURL(data.url);
    } catch (e) {
      setFailed(e instanceof ApiError ? e.message : 'Berkas tidak dapat dibuka.');
    }
  }

  return (
    <Card title="Dokumen organisasi">
      {failed && <Failed message={failed} />}
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : list.data.data.length === 0 ? (
        <Text style={styles.text}>Belum ada dokumen.</Text>
      ) : (
        list.data.data.map((d) => (
          <View key={d.id}>
            <Text style={styles.subheading}>
              {d.title} (versi {d.version})
            </Text>
            <Text style={styles.muted}>
              {d.organization.name} · {d.status} · {d.visibility}
            </Text>
            <Button secondary label={`Buka ${d.title}`} onPress={() => open(d.id)} />
          </View>
        ))
      )}
    </Card>
  );
}
