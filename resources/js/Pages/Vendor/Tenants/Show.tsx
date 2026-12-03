import { Head, Link, useForm, usePoll } from "@inertiajs/react";
import { useEffect, useId, type FormEvent, type ReactNode } from "react";
import StatusBadge from "@/Components/StatusBadge";
import Button from "@/Components/ui/Button";
import VendorLayout from "@/Layouts/VendorLayout";
import { cn } from "@/Lib/utils";
import type { TenantStatus, VendorTenant } from "@/types";

interface Clinic extends VendorTenant {
    databaseName: string | null;
    databaseHost: string | null;
    provisioningStep: string | null;
}

interface StatusOption {
    value: TenantStatus;
    label: string;
    description: string;
}

interface ActivityRow {
    id: number;
    occurredAt: string;
    event: string;
    eventLabel: string;
    actor: string | null;
    context: Record<string, unknown> | null;
}

interface Props {
    clinic: Clinic;
    statusOptions: StatusOption[];
    activity: ActivityRow[];
}

const dateTime = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short" });

function formatDate(value: string | null) {
    return value ? dateTime.format(new Date(value)) : "—";
}

function Detail({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="py-3 sm:grid sm:grid-cols-3 sm:gap-4">
            <dt className="text-sm text-slate-500">{label}</dt>
            <dd className="mt-1 text-sm text-slate-900 sm:col-span-2 sm:mt-0">{children}</dd>
        </div>
    );
}

function StatusForm({ clinic, options }: { clinic: Clinic; options: StatusOption[] }) {
    const reasonId = useId();
    const form = useForm<{ status: TenantStatus; reason: string }>({ status: clinic.status, reason: "" });
    const unchanged = form.data.status === clinic.status;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        // Penangguhan menutup akses BACA rekam medis. Untuk tunggakan, yang
        // benar adalah hanya-baca (FR-M23.4); konfirmasi ini memaksa operator
        // berhenti sejenak sebelum memilih yang salah.
        if (
            form.data.status === "suspended" &&
            !window.confirm(
                `Tangguhkan ${clinic.name}? Seluruh staf klinik tidak akan bisa membuka rekam medis pasien sampai status dipulihkan.\n\nUntuk tunggakan, gunakan "Hanya baca".`,
            )
        ) {
            return;
        }

        form.put(`/tenants/${clinic.slug}/status`, {
            preserveScroll: true,
            onSuccess: () => form.reset("reason"),
        });
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <fieldset>
                <legend className="text-sm font-medium text-slate-700">Status baru</legend>
                <div className="mt-2 space-y-2">
                    {options.map((option) => (
                        <label
                            key={option.value}
                            className={cn(
                                "flex cursor-pointer gap-3 rounded-md border px-3 py-2.5",
                                form.data.status === option.value
                                    ? "border-slate-900 bg-slate-50"
                                    : "border-slate-200 hover:border-slate-300",
                            )}
                        >
                            <input
                                type="radio"
                                name="status"
                                value={option.value}
                                checked={form.data.status === option.value}
                                onChange={() => form.setData("status", option.value)}
                                className="mt-0.5"
                            />
                            <span>
                                <span className="block text-sm font-medium text-slate-900">
                                    {option.label}
                                    {option.value === clinic.status && (
                                        <span className="ml-2 text-xs font-normal text-slate-500">(saat ini)</span>
                                    )}
                                </span>
                                <span className="block text-xs text-slate-600">{option.description}</span>
                            </span>
                        </label>
                    ))}
                </div>
                {form.errors.status && <p className="mt-1.5 text-sm text-rose-600">{form.errors.status}</p>}
            </fieldset>

            <div>
                <label htmlFor={reasonId} className="block text-sm font-medium text-slate-700">
                    Alasan
                </label>
                <textarea
                    id={reasonId}
                    rows={3}
                    required
                    value={form.data.reason}
                    onChange={(e) => form.setData("reason", e.target.value)}
                    aria-invalid={form.errors.reason ? true : undefined}
                    className="mt-1.5 block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm placeholder:text-slate-400 focus:border-slate-900 focus:outline-none focus:ring-1 focus:ring-slate-900 aria-invalid:border-rose-500"
                    placeholder="Misalnya: tagihan Oktober belum dibayar setelah dua kali pengingat."
                />
                {form.errors.reason ? (
                    <p className="mt-1.5 text-sm text-rose-600">{form.errors.reason}</p>
                ) : (
                    <p className="mt-1.5 text-xs text-slate-500">Tercatat di riwayat aktivitas di bawah, bersama nama Anda.</p>
                )}
            </div>

            <Button type="submit" disabled={form.processing || unchanged}>
                {form.processing ? "Menyimpan…" : "Ubah status"}
            </Button>
        </form>
    );
}

function describe(row: ActivityRow): string | null {
    const context = row.context ?? {};
    if (row.event === "tenant_status_changed") {
        return `${String(context.from)} → ${String(context.to)}. Alasan: ${String(context.reason ?? "—")}`;
    }
    if (row.event === "tenant_registered") {
        return `Admin ${String(context.admin_email ?? "—")}, paket ${String(context.plan ?? "—")}`;
    }
    return null;
}

export default function TenantsShow({ clinic, statusOptions, activity }: Props) {
    const provisioning = clinic.status === "provisioning";
    const { start, stop } = usePoll(2000, { only: ["clinic", "activity"] }, { autoStart: false });
    useEffect(() => {
        if (provisioning) start();
        else stop();
    }, [provisioning, start, stop]);

    return (
        <VendorLayout
            title={clinic.name}
            subtitle={
                <a href={clinic.url} target="_blank" rel="noreferrer" className="hover:text-slate-900">
                    {clinic.url}
                </a>
            }
            actions={
                <Link href="/tenants" className="text-sm text-slate-600 hover:text-slate-900">
                    ← Semua klinik
                </Link>
            }
        >
            <Head title={clinic.name} />

            <div className="grid gap-6 lg:grid-cols-5">
                <section className="rounded-lg border border-slate-200 bg-white px-5 lg:col-span-3">
                    <dl className="divide-y divide-slate-100">
                        <Detail label="Status">
                            <StatusBadge status={clinic.status} label={clinic.statusLabel} />
                            {provisioning && (
                                <span className="ml-2 text-xs text-slate-500">
                                    {clinic.provisioningStep ?? "Menunggu worker antrian…"}
                                </span>
                            )}
                        </Detail>
                        <Detail label="Slug">
                            <span className="font-mono">{clinic.slug}</span>
                        </Detail>
                        <Detail label="Paket">{clinic.plan ?? "—"}</Detail>
                        <Detail label="Database">
                            <span className="font-mono">{clinic.databaseName ?? "—"}</span>
                            {clinic.databaseHost && (
                                <span className="block text-xs text-slate-500">{clinic.databaseHost}</span>
                            )}
                        </Detail>
                        <Detail label="Dibuat">{formatDate(clinic.createdAt)}</Detail>
                        <Detail label="Aktif sejak">{formatDate(clinic.activatedAt)}</Detail>
                    </dl>
                </section>

                <section className="rounded-lg border border-slate-200 bg-white p-5 lg:col-span-2">
                    <h2 className="text-base font-semibold">Ubah status</h2>
                    {provisioning ? (
                        <p className="mt-3 text-sm text-slate-600">
                            Status dapat diubah setelah provisioning selesai. Kalau langkahnya tidak bergerak, pastikan
                            worker antrian berjalan (<code className="text-xs">make dev</code>).
                        </p>
                    ) : (
                        <div className="mt-4">
                            {/* key: form dibuat ulang dengan status terbaru setelah tersimpan. */}
                            <StatusForm key={clinic.status} clinic={clinic} options={statusOptions} />
                        </div>
                    )}
                </section>
            </div>

            <section className="mt-8">
                <h2 className="text-base font-semibold">Riwayat aktivitas vendor</h2>
                {activity.length === 0 ? (
                    <p className="mt-3 text-sm text-slate-600">Belum ada aktivitas tercatat.</p>
                ) : (
                    <ol className="mt-3 divide-y divide-slate-100 overflow-hidden rounded-lg border border-slate-200 bg-white">
                        {activity.map((row) => (
                            <li key={row.id} className="px-5 py-3 text-sm">
                                <div className="flex flex-wrap items-baseline justify-between gap-2">
                                    <span className="font-medium">{row.eventLabel}</span>
                                    <time className="text-xs text-slate-500" dateTime={row.occurredAt}>
                                        {formatDate(row.occurredAt)}
                                    </time>
                                </div>
                                <p className="text-xs text-slate-600">{row.actor ?? "Sistem"}</p>
                                {describe(row) && <p className="mt-1 text-xs text-slate-700">{describe(row)}</p>}
                            </li>
                        ))}
                    </ol>
                )}
            </section>
        </VendorLayout>
    );
}
