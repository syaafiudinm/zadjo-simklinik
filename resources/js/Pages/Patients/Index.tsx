import { Head, Link, router } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import IdentityBadge, { type IdentityStatus } from "@/Components/IdentityBadge";
import Pagination, { type Paginated } from "@/Components/Pagination";
import Button from "@/Components/ui/Button";
import { SelectField, TextField } from "@/Components/ui/Field";
import AppShell from "@/Layouts/AppShell";
import { formatDate } from "@/Lib/format";
import { useCan } from "@/Lib/permissions";

interface Row {
    id: string;
    medicalRecordNumber: string;
    name: string;
    nikMasked: string | null;
    birthDate: string;
    sex: string;
    identityStatus: IdentityStatus;
}

interface Props {
    patients: Paginated<Row>;
    filters: { q: string | null; birth_date: string | null; status: string | null };
    statuses: { value: string; label: string }[];
}

export default function PatientsIndex({ patients, filters, statuses }: Props) {
    const can = useCan();
    const [form, setForm] = useState({
        q: filters.q ?? "",
        birth_date: filters.birth_date ?? "",
        status: filters.status ?? "",
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const query = Object.fromEntries(Object.entries(form).filter(([, value]) => value !== ""));
        router.get("/patients", query, { preserveState: true, preserveScroll: true });
    };

    const filtered = Boolean(filters.q || filters.birth_date || filters.status);

    return (
        <AppShell
            title="Pasien"
            subtitle="Cari dengan NIK, nomor rekam medis, atau nama. Membuka data pasien tercatat di jejak audit."
            actions={
                can("patient.create") && (
                    <Link href="/registration" className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800">
                        Daftarkan pasien
                    </Link>
                )
            }
        >
            <Head title="Pasien" />

            <form onSubmit={submit} className="grid gap-4 rounded-lg border border-slate-200 bg-white p-4 sm:grid-cols-6 sm:items-end">
                <div className="sm:col-span-3">
                    <TextField
                        label="NIK, nomor RM, atau nama"
                        autoFocus
                        autoComplete="off"
                        value={form.q}
                        onChange={(e) => setForm({ ...form, q: e.target.value })}
                    />
                </div>
                <TextField
                    label="Tanggal lahir"
                    type="date"
                    value={form.birth_date}
                    onChange={(e) => setForm({ ...form, birth_date: e.target.value })}
                />
                <SelectField label="Status identitas" value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })}>
                    <option value="">Semua</option>
                    {statuses.map((status) => (
                        <option key={status.value} value={status.value}>
                            {status.label}
                        </option>
                    ))}
                </SelectField>
                <Button type="submit" variant="secondary">
                    Cari
                </Button>
            </form>

            <p className="mt-4 text-xs text-slate-500">
                {patients.total === 0
                    ? filtered
                        ? "Tidak ada pasien yang cocok."
                        : "Belum ada pasien."
                    : `Menampilkan ${patients.from}–${patients.to} dari ${patients.total} pasien`}
            </p>

            <div className="mt-2 overflow-x-auto rounded-lg border border-slate-200 bg-white">
                <table className="min-w-full divide-y divide-slate-200 text-sm">
                    <thead className="bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                        <tr>
                            <th scope="col" className="px-4 py-3">No. RM</th>
                            <th scope="col" className="px-4 py-3">Nama</th>
                            <th scope="col" className="px-4 py-3">NIK</th>
                            <th scope="col" className="px-4 py-3">Tanggal lahir</th>
                            <th scope="col" className="px-4 py-3">Status identitas</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {patients.data.map((patient) => (
                            <tr key={patient.id} className="hover:bg-slate-50">
                                <td className="whitespace-nowrap px-4 py-3 font-mono">
                                    <Link href={`/patients/${patient.id}`} className="font-medium text-slate-900 underline-offset-2 hover:underline">
                                        {patient.medicalRecordNumber}
                                    </Link>
                                </td>
                                <td className="px-4 py-3">
                                    <Link href={`/patients/${patient.id}`} className="hover:underline">
                                        {patient.name}
                                    </Link>
                                    <span className="ml-2 text-xs text-slate-500">{patient.sex}</span>
                                </td>
                                <td className="whitespace-nowrap px-4 py-3 font-mono text-slate-600">{patient.nikMasked ?? "—"}</td>
                                <td className="whitespace-nowrap px-4 py-3 text-slate-600">{formatDate(patient.birthDate)}</td>
                                <td className="px-4 py-3">
                                    <IdentityBadge status={patient.identityStatus} />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <Pagination links={patients.links} />
        </AppShell>
    );
}
