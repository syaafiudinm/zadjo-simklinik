import { Head, Link, router, useForm } from "@inertiajs/react";
import axios, { isAxiosError } from "axios";
import { useRef, useState, type FormEvent, type ReactNode } from "react";
import Button from "@/Components/ui/Button";
import { SelectField, TextField } from "@/Components/ui/Field";
import AppShell from "@/Layouts/AppShell";
import { formatDate } from "@/Lib/format";
import { maskedNameMatches } from "@/Lib/maskedName";
import { useCan } from "@/Lib/permissions";
import { cn } from "@/Lib/utils";

interface Option {
    value: string;
    label: string;
}

interface PatientSummary {
    id: string;
    medicalRecordNumber: string;
    name: string;
    birthDate: string;
    sex: string;
    motherName: string | null;
    identityStatus: Option;
    pendingReason: string | null;
}

interface Derived {
    birthDate: string;
    sex: string;
}

type LookupResult =
    | { status: "existing"; patient: PatientSummary; derived: Derived }
    | {
          status: "found" | "not_found" | "ambiguous" | "unavailable";
          maskedName: string | null;
          message: string | null;
          receipt: string;
          derived: Derived;
      }
    /** Permintaan ke server sendiri gagal (jaringan klinik, batas waktu browser). */
    | { status: "failed"; message: string };

interface Props {
    consent: { version: string; text: string };
    consentMethods: Option[];
    sexes: Option[];
    temporaryReasons: string[];
    satusehat: { configured: boolean; fakeMode: boolean };
    /** Pasien yang sedang diantrikan (dari `?patient=`). */
    registered: PatientSummary | null;
    justRegistered: boolean;
    possibleDuplicates: PatientSummary[];
    polyclinics: PolyclinicOption[];
    queuePriorities: Option[];
    /** Pengaturan klinik `queue.suggest_elderly_priority`. */
    suggestElderlyPriority: boolean;
    issuedTicket: Ticket | null;
}

/** Batas di browser sedikit di atas batas server (3 detik ke SATUSEHAT). */
const LOOKUP_TIMEOUT_MS = 6000;

function Panel({ tone, title, children }: { tone: "info" | "success" | "warning"; title: string; children?: ReactNode }) {
    const tones = {
        info: "border-slate-200 bg-slate-50 text-slate-800",
        success: "border-emerald-200 bg-emerald-50 text-emerald-900",
        warning: "border-amber-300 bg-amber-50 text-amber-900",
    };

    return (
        <div role="status" className={cn("rounded-md border px-4 py-3 text-sm", tones[tone])}>
            <p className="font-semibold">{title}</p>
            {children && <div className="mt-1 space-y-1">{children}</div>}
        </div>
    );
}

function PatientCard({ patient, heading, children }: { patient: PatientSummary; heading: string; children?: ReactNode }) {
    const can = useCan();

    return (
        <section className="rounded-lg border border-emerald-200 bg-white p-5">
            <p className="text-xs font-medium uppercase tracking-wide text-emerald-700">{heading}</p>
            <div className="mt-2 flex flex-wrap items-baseline justify-between gap-2">
                <p className="text-lg font-semibold">{patient.name}</p>
                {can("patient.view") && (
                    <Link href={`/patients/${patient.id}`} className="text-sm font-medium text-slate-700 underline-offset-2 hover:underline">
                        Buka data pasien →
                    </Link>
                )}
            </div>
            <dl className="mt-3 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                <div>
                    <dt className="text-slate-500">No. rekam medis</dt>
                    <dd className="font-mono font-medium">{patient.medicalRecordNumber}</dd>
                </div>
                <div>
                    <dt className="text-slate-500">Tanggal lahir</dt>
                    <dd>{formatDate(patient.birthDate)}</dd>
                </div>
                <div>
                    <dt className="text-slate-500">Jenis kelamin</dt>
                    <dd>{patient.sex}</dd>
                </div>
                <div>
                    <dt className="text-slate-500">Status identitas</dt>
                    <dd>
                        {patient.identityStatus.label}
                        {patient.pendingReason && <span className="block text-xs text-amber-700">{patient.pendingReason}</span>}
                    </dd>
                </div>
            </dl>
            {children && <div className="mt-4 border-t border-slate-100 pt-4">{children}</div>}
        </section>
    );
}

interface PolyclinicOption {
    id: number;
    name: string;
    prefix: string;
    waiting: number;
}

interface Ticket {
    id: string;
    displayCode: string;
    queueDate: string;
    issuedAt: string | null;
    polyclinic: string;
    priority: string | null;
    waitingAhead: number;
    patient: { id: string; name: string; medicalRecordNumber: string };
}

/** Usia ≥ 60 tahun disarankan prioritas lansia; petugas tetap bisa mengubahnya. */
function ageOn(birthDate: string, today = new Date()): number {
    const birth = new Date(`${birthDate}T00:00:00`);
    let age = today.getFullYear() - birth.getFullYear();
    const beforeBirthday =
        today.getMonth() < birth.getMonth() || (today.getMonth() === birth.getMonth() && today.getDate() < birth.getDate());
    return beforeBirthday ? age - 1 : age;
}

/** Langkah antrian: pilih poli → ambil nomor (FR-M2.1). */
function QueueStep({
    patient,
    polyclinics,
    priorities,
    suggestElderly,
    onNext,
}: {
    patient: PatientSummary;
    polyclinics: PolyclinicOption[];
    priorities: Option[];
    suggestElderly: boolean;
    onNext: () => void;
}) {
    const can = useCan();
    // Hanya saran yang sudah terisi; petugas tetap bisa memilih "Tanpa prioritas".
    const elderly = suggestElderly && ageOn(patient.birthDate) >= 60;
    const form = useForm({
        patient_id: patient.id,
        polyclinic_id: polyclinics.length === 1 ? String(polyclinics[0].id) : "",
        priority: elderly ? "elderly" : "none",
    });

    if (!can("queue.create")) {
        return (
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-slate-600">Anda tidak berhak mengambil nomor antrian.</p>
                <Button variant="secondary" onClick={onNext}>
                    Daftarkan pasien berikutnya
                </Button>
            </div>
        );
    }

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/queue-entries", { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
                <SelectField
                    label="Poli tujuan"
                    required
                    autoFocus
                    value={form.data.polyclinic_id}
                    onChange={(e) => form.setData("polyclinic_id", e.target.value)}
                    error={form.errors.polyclinic_id ?? form.errors.patient_id}
                >
                    <option value="" disabled>
                        Pilih poli…
                    </option>
                    {polyclinics.map((p) => (
                        <option key={p.id} value={p.id}>
                            {p.name} ({p.prefix}) — {p.waiting} menunggu
                        </option>
                    ))}
                </SelectField>
                <SelectField
                    label="Prioritas"
                    value={form.data.priority}
                    onChange={(e) => form.setData("priority", e.target.value)}
                    error={form.errors.priority}
                    hint={elderly ? "Usia 60 tahun ke atas — disarankan prioritas lansia." : undefined}
                >
                    {priorities.map((p) => (
                        <option key={p.value} value={p.value}>
                            {p.label}
                        </option>
                    ))}
                </SelectField>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <Button type="submit" disabled={form.processing || polyclinics.length === 0}>
                    {form.processing ? "Mengambil…" : "Ambil nomor antrian"}
                </Button>
                <Button variant="ghost" onClick={onNext}>
                    Lewati — pasien berikutnya
                </Button>
                {polyclinics.length === 0 && <p className="text-sm text-rose-700">Tidak ada poli aktif.</p>}
            </div>
        </form>
    );
}

function TicketCard({ ticket, onNext }: { ticket: Ticket; onNext: () => void }) {
    return (
        <section className="space-y-5">
            <div className="print-only-ticket mx-auto max-w-sm rounded-lg border-2 border-slate-900 bg-white p-6 text-center">
                <p className="text-sm font-medium text-slate-600">{ticket.polyclinic}</p>
                <p className="my-3 font-mono text-6xl font-bold tracking-tight">{ticket.displayCode}</p>
                {ticket.priority && <p className="text-sm font-semibold uppercase">Prioritas: {ticket.priority}</p>}
                <p className="mt-3 text-sm">{ticket.patient.name}</p>
                <p className="font-mono text-xs text-slate-600">{ticket.patient.medicalRecordNumber}</p>
                <p className="mt-3 text-xs text-slate-500">
                    {formatDate(ticket.queueDate)} · {ticket.waitingAhead} antrian di depan
                </p>
            </div>
            <div className="flex justify-center gap-3">
                <Button variant="secondary" onClick={() => window.print()}>
                    Cetak karcis
                </Button>
                <Button onClick={onNext} autoFocus>
                    Daftarkan pasien berikutnya
                </Button>
            </div>
        </section>
    );
}

export default function RegistrationCreate({
    consent,
    consentMethods,
    sexes,
    temporaryReasons,
    satusehat,
    registered,
    justRegistered,
    possibleDuplicates,
    polyclinics,
    queuePriorities,
    suggestElderlyPriority,
    issuedTicket,
}: Props) {
    const [nikInput, setNikInput] = useState("");
    const [searching, setSearching] = useState(false);
    const [lookup, setLookup] = useState<LookupResult | null>(null);
    const [nikError, setNikError] = useState<string | null>(null);
    const nameRef = useRef<HTMLInputElement>(null);

    const form = useForm({
        has_nik: true,
        nik: "",
        temporary_reason: "",
        lookup_receipt: "",
        name: "",
        birth_date: "",
        sex: "",
        mother_name: "",
        address: "",
        phone: "",
        consent_method: "",
        consent_version: consent.version,
        consent_given: false,
        confirm_duplicate: false,
    });

    const startOver = () => router.visit("/registration");

    const search = async (event: FormEvent) => {
        event.preventDefault();
        const nik = nikInput.replace(/\s+/g, "");
        setSearching(true);
        setNikError(null);
        setLookup(null);

        try {
            const { data } = await axios.post<LookupResult>("/registration/lookup", { nik }, { timeout: LOOKUP_TIMEOUT_MS });
            setLookup(data);

            if (data.status !== "existing" && data.status !== "failed") {
                // Tanggal lahir & jenis kelamin dari NIK hanya saran: diisi
                // kalau masih kosong, tidak pernah menimpa isian petugas.
                form.setData((current) => ({
                    ...current,
                    nik,
                    lookup_receipt: data.receipt,
                    birth_date: current.birth_date || data.derived.birthDate,
                    sex: current.sex || data.derived.sex,
                }));
                setTimeout(() => nameRef.current?.focus(), 0);
            }
        } catch (error) {
            if (isAxiosError(error) && error.response?.status === 422) {
                setNikError(error.response.data?.errors?.nik?.[0] ?? "NIK tidak valid.");
            } else if (isAxiosError(error) && error.response?.status === 429) {
                setNikError("Terlalu banyak pencarian dalam satu menit. Tunggu sebentar lalu coba lagi.");
            } else {
                // Server klinik tidak menjawab tepat waktu: pendaftaran tetap
                // jalan, pasien tersimpan sebagai "belum dicari".
                setLookup({ status: "failed", message: "Pencarian tidak selesai. Data tetap bisa diisi dan disimpan; pencarian SATUSEHAT diulang otomatis." });
                form.setData((current) => ({ ...current, nik, lookup_receipt: "" }));
                setTimeout(() => nameRef.current?.focus(), 0);
            }
        } finally {
            setSearching(false);
        }
    };

    const chooseMode = (hasNik: boolean) => {
        setLookup(null);
        setNikError(null);
        form.clearErrors();
        form.setData((current) => ({ ...current, has_nik: hasNik, nik: "", lookup_receipt: "", temporary_reason: "" }));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/registration", { preserveScroll: true });
    };

    if (issuedTicket) {
        return (
            <AppShell title="Pendaftaran">
                <Head title="Pendaftaran" />
                <TicketCard ticket={issuedTicket} onNext={startOver} />
            </AppShell>
        );
    }

    if (registered) {
        return (
            <AppShell title="Pendaftaran">
                <Head title="Pendaftaran" />
                <PatientCard patient={registered} heading={justRegistered ? "Pasien baru tersimpan" : "Ambil nomor antrian"}>
                    <QueueStep patient={registered} polyclinics={polyclinics} priorities={queuePriorities} suggestElderly={suggestElderlyPriority} onNext={startOver} />
                </PatientCard>
            </AppShell>
        );
    }

    const showForm = !form.data.has_nik || (lookup !== null && lookup.status !== "existing");
    const masked = lookup && "maskedName" in lookup ? lookup.maskedName : null;
    const nameMatches = lookup?.status === "found" && maskedNameMatches(masked, form.data.name);
    const derived = lookup && "derived" in lookup ? lookup.derived : null;
    const birthMismatch = derived && form.data.birth_date && form.data.birth_date !== derived.birthDate;
    const sexMismatch = derived && form.data.sex && form.data.sex !== derived.sex;

    return (
        <AppShell
            title="Pendaftaran"
            subtitle="Ketik NIK lalu tekan Enter. Pasien lama langsung ditemukan; pasien baru dicari di SATUSEHAT."
        >
            <Head title="Pendaftaran" />

            {(!satusehat.configured || satusehat.fakeMode) && (
                <div className="mb-6 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    {!satusehat.configured
                        ? "Kredensial SATUSEHAT klinik ini belum diisi. Pendaftaran tetap jalan; pasien disimpan sebagai IHS tertunda."
                        : "Mode tiruan aktif: pencarian NIK dijawab SATUSEHAT tiruan, bukan sandbox."}
                </div>
            )}

            <div className="space-y-6">
                <fieldset className="flex gap-2">
                    <legend className="sr-only">Identitas pasien</legend>
                    {[
                        { value: true, label: "Punya NIK" },
                        { value: false, label: "Tanpa NIK (identitas sementara)" },
                    ].map((option) => (
                        <label
                            key={option.label}
                            className={cn(
                                "cursor-pointer rounded-md border px-3 py-1.5 text-sm focus-within:outline-2 focus-within:outline-slate-900",
                                form.data.has_nik === option.value
                                    ? "border-slate-900 bg-slate-900 text-white"
                                    : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50",
                            )}
                        >
                            <input
                                type="radio"
                                name="has_nik"
                                className="sr-only"
                                checked={form.data.has_nik === option.value}
                                onChange={() => chooseMode(option.value)}
                            />
                            {option.label}
                        </label>
                    ))}
                </fieldset>

                {form.data.has_nik && (
                    <form onSubmit={search} className="flex items-start gap-3 rounded-lg border border-slate-200 bg-white p-5">
                        <div className="w-72">
                            <TextField
                                label="NIK"
                                autoFocus
                                required
                                inputMode="numeric"
                                autoComplete="off"
                                maxLength={19}
                                placeholder="16 digit"
                                value={nikInput}
                                onChange={(e) => {
                                    setNikInput(e.target.value);
                                    // NIK berubah setelah dicari: hasil lama tidak berlaku lagi.
                                    if (lookup) setLookup(null);
                                }}
                                error={nikError ?? form.errors.nik}
                            />
                        </div>
                        <Button type="submit" className="mt-7" disabled={searching}>
                            {searching ? "Mencari…" : "Cari"}
                        </Button>
                    </form>
                )}

                {lookup?.status === "existing" && (
                    <PatientCard patient={lookup.patient} heading="Pasien lama — sudah terdaftar di klinik ini">
                        <QueueStep patient={lookup.patient} polyclinics={polyclinics} priorities={queuePriorities} suggestElderly={suggestElderlyPriority} onNext={startOver} />
                    </PatientCard>
                )}
                {lookup?.status === "found" && (
                    <Panel tone="success" title="Ditemukan di SATUSEHAT">
                        <p>
                            Nama di SATUSEHAT (disamarkan): <strong className="font-mono">{lookup.maskedName ?? "—"}</strong>.
                            Ketik nama lengkap pasien sesuai KTP; nomor IHS hanya dipasang kalau namanya cocok.
                        </p>
                    </Panel>
                )}
                {lookup?.status === "not_found" && (
                    <Panel tone="info" title="Tidak ditemukan di SATUSEHAT">
                        <p>Isi data pasien. Pasien disimpan sebagai IHS tertunda dan dicari ulang otomatis.</p>
                    </Panel>
                )}
                {(lookup?.status === "ambiguous" || lookup?.status === "unavailable" || lookup?.status === "failed") && (
                    <Panel tone="warning" title="SATUSEHAT tidak memberi hasil yang bisa dipakai">
                        <p>{lookup.message}</p>
                        <p>Pendaftaran tetap bisa disimpan.</p>
                    </Panel>
                )}

                {showForm && (
                    <form onSubmit={submit} className="space-y-6">
                        <section className="grid gap-5 rounded-lg border border-slate-200 bg-white p-5 sm:grid-cols-2">
                            <h2 className="text-base font-semibold sm:col-span-2">Data pasien</h2>

                            {!form.data.has_nik && (
                                <div className="sm:col-span-2">
                                    <TextField
                                        label="Alasan tanpa NIK"
                                        required
                                        autoFocus
                                        list="temporary-reasons"
                                        value={form.data.temporary_reason}
                                        onChange={(e) => form.setData("temporary_reason", e.target.value)}
                                        error={form.errors.temporary_reason}
                                        hint="Identitas sementara wajib dilengkapi saat NIK tersedia."
                                    />
                                    <datalist id="temporary-reasons">
                                        {temporaryReasons.map((reason) => (
                                            <option key={reason} value={reason} />
                                        ))}
                                    </datalist>
                                </div>
                            )}

                            <div className="sm:col-span-2">
                                <TextField
                                    ref={nameRef}
                                    label="Nama lengkap"
                                    required
                                    autoComplete="off"
                                    value={form.data.name}
                                    onChange={(e) => form.setData("name", e.target.value)}
                                    error={form.errors.name}
                                    hint={
                                        lookup?.status === "found"
                                            ? nameMatches
                                                ? "✓ Cocok dengan nama di SATUSEHAT — nomor IHS akan dipasang."
                                                : `Belum cocok dengan ${lookup.maskedName ?? "nama di SATUSEHAT"}. Kalau disimpan begini, pasien menjadi IHS tertunda untuk ditinjau.`
                                            : undefined
                                    }
                                />
                            </div>
                            <TextField
                                label="Tanggal lahir"
                                type="date"
                                required
                                value={form.data.birth_date}
                                onChange={(e) => form.setData("birth_date", e.target.value)}
                                error={form.errors.birth_date}
                                hint={birthMismatch && derived ? `Berbeda dengan tanggal pada NIK (${formatDate(derived.birthDate)}). Periksa KTP.` : undefined}
                            />
                            <SelectField
                                label="Jenis kelamin"
                                required
                                value={form.data.sex}
                                onChange={(e) => form.setData("sex", e.target.value)}
                                error={form.errors.sex}
                                hint={sexMismatch ? "Berbeda dengan jenis kelamin pada NIK. Periksa KTP." : undefined}
                            >
                                <option value="" disabled>
                                    Pilih…
                                </option>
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
                                hint="Membedakan pasien bernama dan bertanggal lahir sama."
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

                        <section className="space-y-4 rounded-lg border border-slate-200 bg-white p-5">
                            <div className="flex items-baseline justify-between gap-4">
                                <h2 className="text-base font-semibold">Persetujuan pemrosesan data</h2>
                                <span className="text-xs text-slate-500">Versi {consent.version}</span>
                            </div>
                            <p className="rounded-md bg-slate-50 p-3 text-sm leading-relaxed text-slate-700">{consent.text}</p>
                            {form.errors.consent_version && <p className="text-sm text-rose-600">{form.errors.consent_version}</p>}
                            <div className="grid gap-4 sm:grid-cols-2">
                                <SelectField
                                    label="Cara persetujuan"
                                    required
                                    value={form.data.consent_method}
                                    onChange={(e) => form.setData("consent_method", e.target.value)}
                                    error={form.errors.consent_method}
                                >
                                    <option value="" disabled>
                                        Pilih…
                                    </option>
                                    {consentMethods.map((method) => (
                                        <option key={method.value} value={method.value}>
                                            {method.label}
                                        </option>
                                    ))}
                                </SelectField>
                            </div>
                            <label className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={form.data.consent_given}
                                    onChange={(e) => form.setData("consent_given", e.target.checked)}
                                />
                                <span>
                                    Teks di atas sudah dibaca atau dibacakan, dan pasien (atau walinya) menyetujuinya.
                                    {form.errors.consent_given && <span className="block text-rose-600">{form.errors.consent_given}</span>}
                                </span>
                            </label>
                        </section>

                        {possibleDuplicates.length > 0 && form.errors.confirm_duplicate && (
                            <section role="alert" className="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-5 text-sm text-amber-900">
                                <p className="font-semibold">{form.errors.confirm_duplicate}</p>
                                <ul className="space-y-1">
                                    {possibleDuplicates.map((p) => (
                                        <li key={p.id}>
                                            <span className="font-mono">{p.medicalRecordNumber}</span> — {p.name}, {formatDate(p.birthDate)}
                                            {p.motherName && `, ibu ${p.motherName}`} ({p.identityStatus.label})
                                        </li>
                                    ))}
                                </ul>
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={form.data.confirm_duplicate}
                                        onChange={(e) => form.setData("confirm_duplicate", e.target.checked)}
                                    />
                                    Sudah saya periksa — ini pasien yang berbeda.
                                </label>
                            </section>
                        )}

                        <div className="flex items-center gap-3">
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? "Menyimpan…" : "Simpan pasien"}
                            </Button>
                            <Button variant="ghost" onClick={startOver}>
                                Batal
                            </Button>
                        </div>
                    </form>
                )}
            </div>
        </AppShell>
    );
}
