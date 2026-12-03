import { Head, router, useForm } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import Button from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/Field";
import AppShell from "@/Layouts/AppShell";
import { useCan } from "@/Lib/permissions";

interface Credential {
    organizationId: string;
    clientIdMasked: string;
    verifiedAt: string | null;
    lastCheckedAt: string | null;
    lastError: string | null;
}

interface Props {
    fakeMode: boolean;
    environment: { value: string; label: string };
    credential: Credential | null;
}

const dateTime = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short" });

function ConnectionStatus({ credential }: { credential: Credential | null }) {
    if (!credential) {
        return <p className="text-sm text-slate-600">Belum ada kredensial.</p>;
    }

    if (credential.verifiedAt) {
        return (
            <p className="flex items-center gap-2 text-sm text-emerald-700">
                <span aria-hidden className="h-2 w-2 rounded-full bg-emerald-500" />
                Terhubung — diuji {dateTime.format(new Date(credential.verifiedAt))}
            </p>
        );
    }

    return (
        <div className="space-y-1 text-sm">
            <p className="flex items-center gap-2 text-amber-800">
                <span aria-hidden className="h-2 w-2 rounded-full bg-amber-500" />
                Belum terverifikasi
                {credential.lastCheckedAt && ` — terakhir diuji ${dateTime.format(new Date(credential.lastCheckedAt))}`}
            </p>
            {credential.lastError && <p className="text-rose-700">{credential.lastError}</p>}
        </div>
    );
}

export default function SatusehatSettings({ fakeMode, environment, credential }: Props) {
    const can = useCan();
    const canUpdate = can("satusehat.update");
    const [testing, setTesting] = useState(false);
    const form = useForm({
        organization_id: credential?.organizationId ?? "",
        client_id: "",
        client_secret: "",
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put("/settings/satusehat", {
            preserveScroll: true,
            onSuccess: () => form.reset("client_id", "client_secret"),
        });
    };

    const test = () => {
        setTesting(true);
        router.post("/settings/satusehat/test", {}, { preserveScroll: true, onFinish: () => setTesting(false) });
    };

    const keepHint = credential ? "Kosongkan untuk mempertahankan nilai yang tersimpan." : undefined;

    return (
        <AppShell
            title="SATUSEHAT"
            subtitle="Kode akses API klinik ini di platform SATUSEHAT. Diambil dari menu Kode Akses API di satusehat.kemkes.go.id/platform."
        >
            <Head title="SATUSEHAT" />

            {fakeMode && (
                <div role="alert" className="mb-6 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <strong className="font-semibold">Mode tiruan aktif.</strong> Semua panggilan dijawab SATUSEHAT
                    tiruan di aplikasi ini, yang menerima kredensial apa pun — "Terhubung" di sini tidak membuktikan
                    kredensial sungguhan. Set <code className="text-xs">SATUSEHAT_FAKE=false</code> di .env untuk
                    memakai sandbox.
                </div>
            )}

            <div className="grid gap-6 lg:grid-cols-5">
                <section className="rounded-lg border border-slate-200 bg-white p-5 lg:col-span-2">
                    <h2 className="text-base font-semibold">Status koneksi</h2>
                    <dl className="mt-4 space-y-3 text-sm">
                        <div>
                            <dt className="text-slate-500">Environment</dt>
                            <dd className="font-medium">{environment.label}</dd>
                        </div>
                        {credential && (
                            <div>
                                <dt className="text-slate-500">Client ID</dt>
                                <dd className="font-mono">{credential.clientIdMasked}</dd>
                            </div>
                        )}
                        <div>
                            <dt className="text-slate-500">Koneksi</dt>
                            <dd className="mt-1">
                                <ConnectionStatus credential={credential} />
                            </dd>
                        </div>
                    </dl>
                    {credential && canUpdate && (
                        <Button variant="secondary" className="mt-5" onClick={test} disabled={testing}>
                            {testing ? "Menguji…" : "Uji koneksi"}
                        </Button>
                    )}
                </section>

                {canUpdate && (
                    <form onSubmit={submit} className="space-y-5 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-3">
                        <h2 className="text-base font-semibold">{credential ? "Ubah kredensial" : "Isi kredensial"}</h2>
                        <TextField
                            label="Organization ID"
                            required
                            value={form.data.organization_id}
                            onChange={(e) => form.setData("organization_id", e.target.value)}
                            error={form.errors.organization_id}
                        />
                        <TextField
                            label="Client ID"
                            required={!credential}
                            autoComplete="off"
                            value={form.data.client_id}
                            onChange={(e) => form.setData("client_id", e.target.value)}
                            error={form.errors.client_id}
                            hint={keepHint}
                        />
                        <TextField
                            label="Client Secret"
                            type="password"
                            required={!credential}
                            autoComplete="new-password"
                            value={form.data.client_secret}
                            onChange={(e) => form.setData("client_secret", e.target.value)}
                            error={form.errors.client_secret}
                            hint={keepHint ?? "Disimpan terenkripsi dan tidak pernah ditampilkan kembali."}
                        />
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? "Menyimpan…" : "Simpan"}
                        </Button>
                    </form>
                )}
            </div>
        </AppShell>
    );
}
