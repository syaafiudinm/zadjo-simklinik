import { Head, Link, router } from "@inertiajs/react";
import { useState, type ReactNode } from "react";
import IdentityBadge, { type IdentityStatus } from "@/Components/IdentityBadge";
import Button from "@/Components/ui/Button";
import AppShell from "@/Layouts/AppShell";
import { formatDate, formatDateTime } from "@/Lib/format";
import { useCan } from "@/Lib/permissions";

export interface PatientDetail {
    id: string;
    medicalRecordNumber: string;
    nik: string | null;
    name: string;
    birthDate: string;
    sex: { value: string; label: string };
    motherName: string | null;
    address: string | null;
    phone: string | null;
    identityStatus: IdentityStatus;
    temporaryReason: string | null;
    ihsNumber: string | null;
    ihsCheckedAt: string | null;
    ihsAttempts: number;
    ihsNextAttemptAt: string | null;
    ihsRetryStopped: boolean;
    registeredAt: string | null;
}

interface Consent {
    id: number;
    textVersion: string;
    method: string;
    recordedBy: string | null;
    recordedAt: string;
}

interface Amendment {
    id: number;
    occurredAt: string;
    actor: string | null;
    reason: string | null;
    changes: { field: string; old: unknown; new: unknown }[];
}

interface QueueVisit {
    id: string;
    queueDate: string;
    displayCode: string;
    polyclinic: string | null;
    status: { value: string; label: string };
    priority: string | null;
}

interface Props {
    patient: PatientDetail;
    /** null = pengguna tidak berhak melihat antrian (queue.view). */
    queueHistory: QueueVisit[] | null;
    /** null = pengguna tidak berhak melihat persetujuan (consent.view). */
    consents: Consent[] | null;
    amendments: Amendment[];
}

const FIELD_LABEL: Record<string, string> = {
    nik: "NIK",
    name: "Nama",
    birth_date: "Tanggal lahir",
    sex: "Jenis kelamin",
    mother_name: "Nama ibu kandung",
    address: "Alamat",
    phone: "No. HP",
    identity_status: "Status identitas",
    ihs_number: "Nomor IHS",
    ihs_pending_reason: "Alasan IHS tertunda",
    temporary_reason: "Alasan identitas sementara",
};

const show = (value: unknown) => (value === null || value === undefined || value === "" ? "—" : String(value));

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="rounded-lg border border-slate-200 bg-white p-5">
            <h2 className="text-base font-semibold">{title}</h2>
            <div className="mt-4">{children}</div>
        </section>
    );
}

function Item({ label, children, mono = false }: { label: string; children: ReactNode; mono?: boolean }) {
    return (
        <div>
            <dt className="text-slate-500">{label}</dt>
            <dd className={mono ? "font-mono" : undefined}>{children}</dd>
        </div>
    );
}

export default function PatientsShow({ patient, consents, amendments, queueHistory }: Props) {
    const can = useCan();
    const [searching, setSearching] = useState(false);

    const searchAgain = () => {
        setSearching(true);
        router.post(`/patients/${patient.id}/ihs-lookup`, {}, { preserveScroll: true, onFinish: () => setSearching(false) });
    };

    return (
        <AppShell
            title={patient.name}
            subtitle={
                <span className="font-mono">
                    {patient.medicalRecordNumber}
                    {patient.registeredAt && <span className="font-sans"> · terdaftar {formatDateTime(patient.registeredAt)}</span>}
                </span>
            }
            actions={
                <div className="flex gap-2">
                    <Link href="/patients" className="rounded-md px-4 py-2 text-sm text-slate-600 hover:bg-slate-100">
                        Kembali ke daftar
                    </Link>
                    {can("queue.create") && (
                        <Link
                            href={`/registration?patient=${patient.id}`}
                            className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800"
                        >
                            Ambil nomor antrian
                        </Link>
                    )}
                    {can("patient.update") && (
                        <Link
                            href={`/patients/${patient.id}/edit`}
                            className="rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-800 hover:bg-slate-50"
                        >
                            Ubah identitas
                        </Link>
                    )}
                </div>
            }
        >
            <Head title={`${patient.medicalRecordNumber} · Pasien`} />

            <div className="grid gap-6 lg:grid-cols-3">
                <div className="space-y-6 lg:col-span-2">
                    <Section title="Identitas">
                        <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <Item label="NIK" mono>
                                {patient.nik ?? <span className="font-sans text-slate-500">Tanpa NIK</span>}
                            </Item>
                            <Item label="Tanggal lahir">{formatDate(patient.birthDate)}</Item>
                            <Item label="Jenis kelamin">{patient.sex.label}</Item>
                            <Item label="Nama ibu kandung">{show(patient.motherName)}</Item>
                            <Item label="No. HP">{show(patient.phone)}</Item>
                            <div className="sm:col-span-2">
                                <Item label="Alamat">{show(patient.address)}</Item>
                            </div>
                        </dl>
                    </Section>

                    {queueHistory !== null && (
                        <Section title="Riwayat antrian">
                            {queueHistory.length === 0 ? (
                                <p className="text-sm text-slate-500">Belum pernah mengambil nomor antrian.</p>
                            ) : (
                                <table className="min-w-full text-sm">
                                    <thead className="text-left text-xs uppercase tracking-wide text-slate-500">
                                        <tr>
                                            <th scope="col" className="pb-2 pr-4">Tanggal</th>
                                            <th scope="col" className="pb-2 pr-4">Nomor</th>
                                            <th scope="col" className="pb-2 pr-4">Poli</th>
                                            <th scope="col" className="pb-2">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {queueHistory.map((visit) => (
                                            <tr key={visit.id}>
                                                <td className="py-2 pr-4">{formatDate(visit.queueDate)}</td>
                                                <td className="py-2 pr-4 font-mono">{visit.displayCode}</td>
                                                <td className="py-2 pr-4">{visit.polyclinic ?? "—"}</td>
                                                <td className="py-2">
                                                    {visit.status.label}
                                                    {visit.priority && <span className="ml-1 text-xs text-amber-700">· {visit.priority}</span>}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </Section>
                    )}

                    <Section title="Riwayat perubahan identitas">
                        {amendments.length === 0 ? (
                            <p className="text-sm text-slate-500">Identitas belum pernah diubah sejak didaftarkan.</p>
                        ) : (
                            <ol className="space-y-4 text-sm">
                                {amendments.map((amendment) => (
                                    <li key={amendment.id} className="border-l-2 border-slate-200 pl-4">
                                        <p className="text-slate-500">
                                            {formatDateTime(amendment.occurredAt)} · {amendment.actor ?? "Sistem"}
                                        </p>
                                        <p className="mt-1">
                                            <span className="text-slate-500">Alasan:</span> {amendment.reason}
                                        </p>
                                        <ul className="mt-1 space-y-0.5">
                                            {amendment.changes.map((change) => (
                                                <li key={change.field}>
                                                    {FIELD_LABEL[change.field] ?? change.field}:{" "}
                                                    <span className="text-slate-500 line-through">{show(change.old)}</span> → {show(change.new)}
                                                </li>
                                            ))}
                                        </ul>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </Section>
                </div>

                <div className="space-y-6">
                    <Section title="SATUSEHAT">
                        <dl className="space-y-3 text-sm">
                            <Item label="Status identitas">
                                <IdentityBadge status={patient.identityStatus} showReason />
                            </Item>
                            {patient.temporaryReason && <Item label="Alasan tanpa NIK">{patient.temporaryReason}</Item>}
                            <Item label="Nomor IHS" mono>
                                {show(patient.ihsNumber)}
                            </Item>
                            <Item label="Terakhir dicari">
                                {patient.ihsCheckedAt ? `${formatDateTime(patient.ihsCheckedAt)} (${patient.ihsAttempts}×)` : "Belum pernah"}
                            </Item>
                            {patient.identityStatus.value === "ihs_pending" && (
                                <Item label="Pencarian ulang otomatis">
                                    {patient.ihsNextAttemptAt
                                        ? new Date(patient.ihsNextAttemptAt) <= new Date()
                                            ? "Pada jalan berikutnya (tiap jam)"
                                            : `Sekitar ${formatDateTime(patient.ihsNextAttemptAt)}`
                                        : patient.ihsRetryStopped
                                          ? "Dihentikan setelah 14 hari tanpa hasil — perlu ditinjau petugas"
                                          : "Tidak dicari ulang — alasannya perlu ditinjau petugas"}
                                </Item>
                            )}
                        </dl>
                        {patient.identityStatus.value === "ihs_pending" && can("patient.update") && (
                            <div className="mt-4 space-y-2">
                                <Button variant="secondary" className="w-full" disabled={searching} onClick={searchAgain}>
                                    {searching ? "Mencari…" : "Cari ulang di SATUSEHAT"}
                                </Button>
                                {patient.identityStatus.pendingReasonCode === "name_mismatch" && (
                                    <p className="text-xs text-slate-500">
                                        Kalau nama salah ketik, betulkan lewat “Ubah identitas” — pasien otomatis dicari ulang.
                                    </p>
                                )}
                            </div>
                        )}
                    </Section>

                    {consents !== null && (
                        <Section title="Persetujuan pemrosesan data">
                            {consents.length === 0 ? (
                                <p className="text-sm text-rose-700">Belum ada persetujuan tercatat.</p>
                            ) : (
                                <ul className="space-y-3 text-sm">
                                    {consents.map((consent) => (
                                        <li key={consent.id}>
                                            <p className="font-medium">Versi {consent.textVersion}</p>
                                            <p className="text-slate-600">
                                                {consent.method} · {formatDateTime(consent.recordedAt)}
                                                {consent.recordedBy && ` · dicatat ${consent.recordedBy}`}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Section>
                    )}
                </div>
            </div>
        </AppShell>
    );
}
