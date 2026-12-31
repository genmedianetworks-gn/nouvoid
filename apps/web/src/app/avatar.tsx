import styles from "./screens.module.css";

export function Avatar({ name }: { name: string }) {
  return (
    <i className={styles.avatar} aria-hidden="true">
      {name.trim().charAt(0).toUpperCase()}
    </i>
  );
}
