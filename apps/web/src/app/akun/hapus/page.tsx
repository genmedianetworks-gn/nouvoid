import type { Metadata } from "next";
import { DeleteAccount } from "./delete-account";

export const metadata: Metadata = { title: "Hapus akun" };

export default function Page() {
  return <DeleteAccount />;
}
