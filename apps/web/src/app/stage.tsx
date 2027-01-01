"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import { BIKES } from "./bikes";
import styles from "./stage.module.css";

/** Panggung beranda: kata besar di belakang motor, panah kuning mengganti motor dan warna ruangan. */
export function Stage({ children }: { children: ReactNode }) {
  const [index, setIndex] = useState(0);
  const start = useRef<number | null>(null);
  const count = BIKES.length;
  const step = (by: number) => setIndex((i) => (i + by + count) % count);

  // Kepala dan kaki halaman ikut warna motor; dikembalikan saat beranda ditinggalkan.
  useEffect(() => {
    document.documentElement.style.setProperty("--room", BIKES[index].paint);
    return () => void document.documentElement.style.removeProperty("--room");
  }, [index]);

  return (
    <div className={styles.stage}>
      <h1 className={styles.word}>
        <span className={styles.hidden}>Nouvo Indonesia</span>
        <span aria-hidden="true">NOUVO</span>
      </h1>
      <section
        className={styles.bikes}
        aria-roledescription="carousel"
        aria-label="Foto motor Nouvo"
        onPointerDown={(e) => (start.current = e.clientX)}
        onPointerUp={(e) => {
          const moved = e.clientX - (start.current ?? e.clientX);
          if (Math.abs(moved) > 40) step(moved < 0 ? 1 : -1);
        }}
      >
        {BIKES.map((bike, i) => {
          const offset = (i - index + count) % count;
          return (
            // Foto luar dari Wikimedia; next/image tidak dipakai untuk foto contoh.
            // eslint-disable-next-line @next/next/no-img-element
            <img
              key={bike.src}
              src={bike.src}
              alt={offset === 0 ? bike.name : ""}
              data-pos={offset === 0 ? "now" : offset === 1 ? "next" : "prev"}
              draggable={false}
            />
          );
        })}
        <button type="button" className={styles.prev} onClick={() => step(-1)} aria-label="Motor sebelumnya">
          <Arrow d="M15 8H1.6M7 2.4 1.4 8 7 13.6" />
        </button>
        <button type="button" className={styles.next} onClick={() => step(1)} aria-label="Motor berikutnya">
          <Arrow d="M1 8h13.4M9 2.4 14.6 8 9 13.6" />
        </button>
      </section>
      <p className={styles.hidden} aria-live="polite">
        {BIKES[index].name}
      </p>
      <div className={styles.panel}>{children}</div>
    </div>
  );
}

function Arrow({ d }: { d: string }) {
  return (
    <svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.7" aria-hidden="true">
      <path d={d} />
    </svg>
  );
}
