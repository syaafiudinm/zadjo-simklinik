import { Head, router, useForm } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import Button from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/Field";
import AppShell from "@/Layouts/AppShell";
import { formatDateTime } from "@/Lib/format";
import { useCan } from "@/Lib/permissions";

interface DisplayRow {
    id: number;
    name: string;
    /** null = semua poli aktif. */
    polyclinics: string[] | null;
    createdBy: string | null;
    createdAt: string | null;
    lastSeenAt: string | null;
    revokedAt: string | null;
}

interface Props {
    displays: DisplayRow[];
    polyclinics: { id: number; name: string }[];
    issuedUrl: string | null;
}

function IssuedUrl({ url }: { url: string }) {
    const [copied, setCopied] = useState(false);
    const copy = () => {
        void navigator.clipboard?.writeText(url).then(() => setCopied(true));
    };

    return (
        <div className="rounded-lg border border-amber-300 bg-amber-50 p-5">
            <h2 className="font-semibold text-amber-900">Alamat display — salin sekarang</h2>
            <p className="mt-1 text-sm text-amber-900">
                Buka alamat ini di browser TV ruang tunggu lalu tekan “Aktifkan suara &amp; layar penuh”. Alamat ini tidak
                bisa ditampilkan lagi; kalau hilang, cabut display ini dan buat yang baru.
            </p>
            <div className="mt-3 flex gap-2">
                <code className="flex-1 overflow-x-auto rounded-md bg-white px-3 py-2 text-sm ring-1 ring-amber-300">{url}</code>
                <Button variant="secondary" onClick={copy}>
                    {copied ? "Tersalin" : "Salin"}
                </Button>
            </div>
        </div>
    );
}

export default function SettingsDisplays({ displays, polyclinics, issuedUrl }: Props) {
    const can = useCan();
    const canUpdate = can("clinic_setting.update");
    const form = useForm<{ name: string; polyclinic_ids: number[] }>({ name: "", polyclinic_ids: [] });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/settings/displays", { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const toggle = (id: number) =>
        form.setData(
            "polyclinic_ids",
            form.data.polyclinic_ids.includes(id) ? form.data.polyclinic_ids.filter((x) => x !== id) : [...form.data.polyclinic_ids, id],
        );

    const revoke = (d: DisplayRow) => {
        if (window.confirm(`Cabut display "${d.name}"? Layar itu langsung berhenti menampilkan antrian.`)) {
            router.post(`/settings/displays/${d.id}/revoke`, {}, { preserveScroll: true });
        }
    };

    return (
        <AppShell title="Display ruang tunggu" subtitle="Layar TV yang menampilkan nomor antrian tanpa login petugas">
            <Head title="Display ruang tunggu" />

            <div className="space-y-6">
                {issuedUrl && <IssuedUrl url={issuedUrl} />}

                {canUpdate && (
                    <form onSubmit={submit} className="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
                        <h2 className="text-base font-semibold">Tambah display</h2>
                        <TextField
                            label="Nama"
                            value={form.data.name}
                            onChange={(e) => form.setData("name", e.target.value)}
                            error={form.errors.name}
                            placeholder="TV Ruang Tunggu"
                        />
                        <fieldset>
                            <legend className="text-sm font-medium text-slate-700">Poli yang ditampilkan</legend>
                            <p className="text-xs text-slate-500">Kosongkan untuk semua poli aktif.</p>
                            <div className="mt-2 flex flex-wrap gap-4">
                                {polyclinics.map((p) => (
                                    <label key={p.id} className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={form.data.polyclinic_ids.includes(p.id)}
                                            onChange={() => toggle(p.id)}
                                            className="rounded border-slate-300"
                                        />
                                        {p.name}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <Button type="submit" disabled={form.processing}>
                            Buat alamat display
                        </Button>
                    </form>
                )}

                <section className="rounded-lg border border-slate-200 bg-white p-5">
                    <h2 className="text-base font-semibold">Daftar display</h2>
                    <p className="mt-1 text-sm text-slate-500">
                        Layar ini hanya menampilkan nomor dan poli — tidak pernah nama pasien.
                    </p>
                    {displays.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-500">Belum ada display.</p>
                    ) : (
                        <table className="mt-4 w-full text-left text-sm">
                            <thead className="text-xs text-slate-500 uppercase">
                                <tr>
                                    <th className="py-2 pr-4 font-medium">Nama</th>
                                    <th className="py-2 pr-4 font-medium">Poli</th>
                                    <th className="py-2 pr-4 font-medium">Dibuat</th>
                                    <th className="py-2 pr-4 font-medium">Terakhir aktif</th>
                                    <th className="py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {displays.map((d) => (
                                    <tr key={d.id} className={d.revokedAt ? "text-slate-400" : undefined}>
                                        <td className="py-2 pr-4 font-medium">{d.name}</td>
                                        <td className="py-2 pr-4">{d.polyclinics ? d.polyclinics.join(", ") : "Semua poli"}</td>
                                        <td className="py-2 pr-4">
                                            {d.createdAt ? formatDateTime(d.createdAt) : "—"}
                                            {d.createdBy && <span className="block text-xs text-slate-500">{d.createdBy}</span>}
                                        </td>
                                        <td className="py-2 pr-4">{d.lastSeenAt ? formatDateTime(d.lastSeenAt) : "Belum pernah"}</td>
                                        <td className="py-2 text-right">
                                            {d.revokedAt ? (
                                                <span>Dicabut {formatDateTime(d.revokedAt)}</span>
                                            ) : (
                                                canUpdate && (
                                                    <Button variant="ghost" className="px-3 py-1.5 text-xs" onClick={() => revoke(d)}>
                                                        Cabut
                                                    </Button>
                                                )
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </AppShell>
    );
}
