import { Head, Link } from "@inertiajs/react";
import type { ReactNode } from "react";
import IdentityBadge, { type IdentityStatus } from "@/Components/IdentityBadge";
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

interface Props {
    patient: PatientDetail;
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

export default function PatientsShow({ patient, consents, amendments }: Props) {
    const can = useCan();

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

                    <Section title="Riwayat antrian">
                        <p className="text-sm text-slate-500">Tersedia setelah modul antrian (S2-06).</p>
                    </Section>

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
                        </dl>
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
