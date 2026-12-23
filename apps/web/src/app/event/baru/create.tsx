"use client";

import { useRouter } from "next/navigation";
import { useRef } from "react";
import { api } from "@/lib/api";
import { Card, Loaded, LoginForm } from "../../bukti/proof";
import { useToken } from "../../bukti/session";
import { useLoad } from "../../bukti/use-load";
import { eventFields } from "../event-form";
import { Form, Frame } from "../parts";

export function Create() {
  const token = useToken();

  return (
    <Frame title="Buat event gratis">
      {token ? (
        <Inner token={token} />
      ) : (
        <Card title="Masuk sebagai pengurus">
          <LoginForm onDone={() => {}} />
        </Card>
      )}
    </Frame>
  );
}

function Inner({ token }: { token: string }) {
  const router = useRouter();
  const created = useRef(0);
  const mine = useLoad(`create-${token}`, () =>
    api<{ can_create_for: { id: number; name: string }[] }>("/me/managed-events", { token }),
  );

  return (
    <Loaded {...mine}>
      {({ can_create_for }) =>
        can_create_for.length === 0 ? (
          <p>Akun ini tidak bisa membuat event.</p>
        ) : (
          <Card title="Data event">
            <Form
              button="Simpan sebagai draf"
              fields={[
                {
                  name: "organization_id",
                  label: "Penyelenggara",
                  type: "select",
                  options: Object.fromEntries(can_create_for.map((o) => [String(o.id), o.name])),
                },
                ...eventFields(),
              ]}
              send={async ({ organization_id, ...body }) => {
                const result = await api<{ data: { id: number } }>(`/organizations/${organization_id}/events`, {
                  method: "POST",
                  token,
                  body,
                });
                created.current = result.data.id;
              }}
              done={() => router.push(`/event/${created.current}`)}
            />
          </Card>
        )
      }
    </Loaded>
  );
}
