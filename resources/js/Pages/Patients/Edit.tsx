import { Head, Link, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import Button from "@/Components/ui/Button";
import { SelectField, TextField } from "@/Components/ui/Field";
import AppShell from "@/Layouts/AppShell";
import type { PatientDetail } from "./Show";

interface Props {
    patient: PatientDetail;
    sexes: { value: string; label: string }[];
    reasonMinLength: number;
}

export default function PatientsEdit({ patient, sexes, reasonMinLength }: Props) {
    const form = useForm({
        nik: patient.nik ?? "",
        name: patient.name,
        birth_date: patient.birthDate,
        sex: patient.sex.value,
        mother_name: patient.motherName ?? "",
        address: patient.address ?? "",
        phone: patient.phone ?? "",
        reason: "",
    });

    const nikChanged = form.data.nik.replace(/\s+/g, "") !== (patient.nik ?? "");

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(`/patients/${patient.id}`, { preserveScroll: true });
    };

    return (
        <AppShell
            title="Ubah identitas pasien"
            subtitle={
                <>
                    <span className="font-mono">{patient.medicalRecordNumber}</span> · Setiap perubahan wajib beralasan dan
                    tercatat di jejak audit beserta nilai sebelumnya.
                </>
            }
        >
            <Head title={`Ubah ${patient.medicalRecordNumber}`} />

            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <section className="grid gap-5 rounded-lg border border-slate-200 bg-white p-5 sm:grid-cols-2">
                    <div className="sm:col-span-2">
                        <TextField
                            label="NIK"
                            inputMode="numeric"
                            autoComplete="off"
                            maxLength={19}
                            required={patient.nik !== null}
                            value={form.data.nik}
                            onChange={(e) => form.setData("nik", e.target.value)}
                            error={form.errors.nik}
                            hint={
                                nikChanged
                                    ? patient.nik === null
                                        ? "Identitas sementara akan dilengkapi: pasien menjadi IHS tertunda dan dicari ulang di SATUSEHAT."
                                        : "NIK berubah: nomor IHS lama dilepas, pasien menjadi IHS tertunda dan dicari ulang di SATUSEHAT."
                                    : patient.nik === null
                                      ? "Isi saat NIK pasien sudah tersedia."
                                      : undefined
                            }
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <TextField
                            label="Nama lengkap"
                            required
                            autoFocus
                            autoComplete="off"
                            value={form.data.name}
                            onChange={(e) => form.setData("name", e.target.value)}
                            error={form.errors.name}
                        />
                    </div>
                    <TextField
                        label="Tanggal lahir"
                        type="date"
                        required
                        value={form.data.birth_date}
                        onChange={(e) => form.setData("birth_date", e.target.value)}
                        error={form.errors.birth_date}
                    />
                    <SelectField
                        label="Jenis kelamin"
                        required
                        value={form.data.sex}
                        onChange={(e) => form.setData("sex", e.target.value)}
                        error={form.errors.sex}
                    >
                        {sexes.map((sex) => (
                            <option key={sex.value} value={sex.value}>
                                {sex.label}
                            </option>
                        ))}
                    </SelectField>
                    <TextField
                        label="Nama ibu kandung"
                        autoComplete="off"
                        value={form.data.mother_name}
                        onChange={(e) => form.setData("mother_name", e.target.value)}
                        error={form.errors.mother_name}
                    />
                    <TextField
                        label="No. HP"
                        type="tel"
                        autoComplete="off"
                        value={form.data.phone}
                        onChange={(e) => form.setData("phone", e.target.value)}
                        error={form.errors.phone}
                    />
                    <div className="sm:col-span-2">
                        <TextField
                            label="Alamat"
                            autoComplete="off"
                            value={form.data.address}
                            onChange={(e) => form.setData("address", e.target.value)}
                            error={form.errors.address}
                        />
                    </div>
                </section>

                <section className="rounded-lg border border-slate-200 bg-white p-5">
                    <label htmlFor="reason" className="block text-sm font-medium text-slate-700">
                        Alasan perubahan
                    </label>
                    <textarea
                        id="reason"
                        required
                        minLength={reasonMinLength}
                        rows={3}
                        value={form.data.reason}
                        onChange={(e) => form.setData("reason", e.target.value)}
                        aria-invalid={form.errors.reason ? true : undefined}
                        className="mt-1.5 block w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-slate-900 focus:outline-none focus:ring-1 focus:ring-slate-900 aria-invalid:border-rose-500"
                        placeholder="Contoh: salah ketik nama saat pendaftaran, dikoreksi sesuai KTP."
                    />
                    {form.errors.reason ? (
                        <p className="mt-1.5 text-sm text-rose-600">{form.errors.reason}</p>
                    ) : (
                        <p className="mt-1.5 text-xs text-slate-500">Minimal {reasonMinLength} karakter. Tercatat permanen di jejak audit.</p>
                    )}
                </section>

                <div className="flex items-center gap-3">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? "Menyimpan…" : "Simpan perubahan"}
                    </Button>
                    <Link href={`/patients/${patient.id}`} className="rounded-md px-4 py-2 text-sm text-slate-600 hover:bg-slate-100">
                        Batal
                    </Link>
                </div>
            </form>
        </AppShell>
    );
}
