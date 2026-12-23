"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Card, LoginForm } from "../bukti/proof";
import { setToken, useToken } from "../bukti/session";
import styles from "../bukti/proof.module.css";

export function Frame({ title, children }: { title: string; children: ReactNode }) {
  const token = useToken();

  return (
    <main className={styles.page}>
      <p>
        <Link href="/merchandise">Katalog</Link> · <Link href="/pesanan">Pesanan saya</Link> · <Link href="/penjual">Panel penjual</Link> ·{" "}
        <Link href="/laporan-organisasi">Laporan</Link>
      </p>
      <h1 className={styles.title}>{title}</h1>
      {children}
      {token && (
        <button type="button" className={styles.secondary} onClick={() => setToken(null)}>
          Keluar
        </button>
      )}
    </main>
  );
}

export function SignIn({ title = "Masuk dulu" }: { title?: string }) {
  return (
    <Card title={title}>
      <LoginForm onDone={() => {}} />
      <p>
        <Link href="/daftar">Buat akun baru</Link> · <Link href="/lupa-password">Lupa password</Link>
      </p>
    </Card>
  );
}
