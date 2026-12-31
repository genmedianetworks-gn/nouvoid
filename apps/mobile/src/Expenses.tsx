import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Text, View } from 'react-native';

import { api, ApiError, type Page } from './api';
import { rupiah } from './finance';
import { Button, Card, Photo, styles, VoteBar } from './ui';

type Expense = {
  id: number;
  category: string;
  amount: number;
  status: string;
  organization: { id: number; name: string };
  tally: { approve: number; auto: number; reject: number; waiting: number; minimum: number } | null;
};

type FinanceOrganization = { organization: { id: number; name: string } };

const STATUS_LABELS: Record<string, string> = {
  diajukan: 'Diajukan',
  disetujui: 'Disetujui, belum dibayar',
  ditolak: 'Ditolak',
  dibatalkan: 'Dibatalkan',
  dibayar: 'Dibayar',
  tercatat: 'Dibayar dan tercatat',
};

/** Pembuktian baca saja: status pengajuan dan persetujuan dari API. */
export function MyExpenses({ token }: { token: string }) {
  const [rows, setRows] = useState<{ waiting: number; expenses: Expense[] } | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    async function fetchAll() {
      const [mine, queue] = await Promise.all([
        api<{ data: FinanceOrganization[] }>('/me/finance', { token }),
        api<{ data: unknown[]; meta: { total: number } }>('/me/approvals', { token }),
      ]);
      const pages = await Promise.all(
        mine.data.map((row) =>
          api<Page<Expense>>(`/organizations/${row.organization.id}/expenses`, { token }),
        ),
      );
      setRows({ waiting: queue.meta.total, expenses: pages.flatMap((page) => page.data) });
    }
    fetchAll().catch((e: ApiError) => setError(e.message));
  }, [token]);

  useEffect(load, [load]);

  return (
    <Card title="Pengeluaran">
      {error ? (
        <>
          <Text style={styles.text} accessibilityRole="alert">
            {error}
          </Text>
          <Button secondary label="Coba lagi" onPress={load} />
        </>
      ) : rows === null ? (
        <ActivityIndicator />
      ) : (
        <>
          <Text style={styles.text}>Menunggu suara Anda: {rows.waiting}</Text>
          {rows.expenses.length === 0 && <Text style={styles.text}>Belum ada pengajuan.</Text>}
          {rows.expenses.map((expense) => (
            <View key={expense.id} style={styles.tile}>
              <Photo name={`expense-${expense.id}`} />
              <Text style={styles.price}>{rupiah(expense.amount)}</Text>
              <Text style={styles.subheading}>{expense.category}</Text>
              <Text style={styles.muted}>
                {expense.organization.name} · {STATUS_LABELS[expense.status] ?? expense.status}
              </Text>
              {expense.tally && (
                <>
                  <VoteBar yes={expense.tally.approve + expense.tally.auto} no={expense.tally.reject} waiting={expense.tally.waiting} />
                  <Text style={styles.muted}>
                    Setuju {expense.tally.approve}/{expense.tally.minimum} · tolak {expense.tally.reject} · belum {expense.tally.waiting}
                  </Text>
                </>
              )}
            </View>
          ))}
          <Button secondary label="Muat ulang" onPress={load} />
        </>
      )}
    </Card>
  );
}
