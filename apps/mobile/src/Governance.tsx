import { useState } from 'react';
import { ActivityIndicator, Text, View } from 'react-native';

import { api, type Organization, type Page } from './api';
import { useFetch } from './Events';
import { Failed } from './Forum';
import { Button, Card, styles, Avatar, Photo } from './ui';

type Board = {
  term: { name: string; starts_on: string; ends_on: string; status: string } | null;
  assignments: { id: number; position: string; unit: string | null; member_name: string; supervisory: boolean }[];
};

/** Struktur pengurus aktif per organisasi. Perlu login. */
export function Governance({ token }: { token: string }) {
  const [selected, setSelected] = useState<Organization | null>(null);
  const organizations = useFetch(() => api<Page<Organization>>('/organizations?per_page=100'), 'governance-organizations');

  return (
    <Card title="Struktur pengurus">
      {organizations.error ? (
        <Failed message={organizations.error} retry={organizations.reload} />
      ) : !organizations.data ? (
        <ActivityIndicator />
      ) : (
        <View style={styles.chips}>
          {organizations.data.data.map((o) => (
            <Button key={o.id} secondary={selected?.id !== o.id} label={o.name} onPress={() => setSelected(o)} />
          ))}
        </View>
      )}
      {selected && <BoardView key={selected.id} token={token} organization={selected} />}
    </Card>
  );
}

function BoardView({ token, organization }: { token: string; organization: Organization }) {
  const board = useFetch(
    () => api<{ data: Board }>(`/organizations/${organization.id}/board`, { token }),
    `board-${organization.id}`,
  );

  if (board.error) return <Failed message={board.error} retry={board.reload} />;
  if (!board.data) return <ActivityIndicator />;
  const { term, assignments } = board.data.data;

  return (
    <>
      <Photo name={`org-${organization.id}`} />
      <View style={styles.profile}>
        <Text style={styles.heading}>{organization.name}</Text>
        <Text style={styles.muted}>{term ? `${term.name} (${term.starts_on} sampai ${term.ends_on})` : 'Belum ada periode aktif.'}</Text>
      </View>
      {assignments.map((a) => (
        <View key={a.id} style={styles.person}>
          <Avatar name={a.member_name} />
          <View style={styles.grow}>
            <Text style={styles.subheading}>{a.member_name}</Text>
            <Text style={styles.muted}>
              {a.position}
              {a.unit ? ` · ${a.unit}` : ''}
              {a.supervisory ? ' · badan pengawas' : ''}
            </Text>
          </View>
        </View>
      ))}
    </>
  );
}
