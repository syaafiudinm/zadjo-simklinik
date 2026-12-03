import { Head, Link, usePoll } from "@inertiajs/react";
import { useEffect } from "react";
import StatusBadge from "@/Components/StatusBadge";
import VendorLayout from "@/Layouts/VendorLayout";
import type { VendorTenant } from "@/types";

interface ProvisioningFailure {
    slug: string;
    step: string | null;
    message: string;
}

interface Props {
    tenants: VendorTenant[];
    provisioningFailures: ProvisioningFailure[];
}

const dateFormat = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium" });

export default function TenantsIndex({ tenants, provisioningFailures }: Props) {
    const provisioning = tenants.some((tenant) => tenant.status === "provisioning");

    // Selama ada klinik yang sedang disiapkan, muat ulang daftar tiap 2 detik
    // supaya status "Aktif" (atau kegagalannya) muncul tanpa refresh manual.
    const { start, stop } = usePoll(2000, { only: ["tenants", "provisioningFailures"] }, { autoStart: false });
    useEffect(() => {
        if (provisioning) start();
        else stop();
    }, [provisioning, start, stop]);

    return (
        <VendorLayout
            title="Klinik"
            subtitle="Registry tenant dari database pusat. Panel ini tidak dapat membuka data klinis klinik mana pun."
            actions={
                <Link
                    href="/tenants/create"
                    className="inline-flex items-center rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800"
                >
                    Klinik baru
                </Link>
            }
        >
            <Head title="Klinik" />

            {provisioningFailures.length > 0 && (
                <div role="alert" className="mb-6 space-y-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                    {provisioningFailures.map((failure) => (
                        <p key={failure.slug}>
                            <strong className="font-semibold">Provisioning {failure.slug} gagal</strong>
                            {failure.step && ` pada langkah "${failure.step}"`}: {failure.message} Semua yang sempat
                            dibuat sudah dibersihkan; perbaiki penyebabnya lalu daftarkan ulang.
                        </p>
                    ))}
                </div>
            )}

            {tenants.length === 0 ? (
                <p className="rounded-lg border border-dashed border-slate-300 bg-white p-6 text-sm text-slate-600">
                    Belum ada klinik. Daftarkan klinik pertama lewat tombol <strong>Klinik baru</strong>.
                </p>
            ) : (
                <div className="overflow-hidden rounded-lg border border-slate-200 bg-white">
                    <table className="w-full text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-left text-xs font-medium uppercase tracking-wide text-slate-500">
                            <tr>
                                <th scope="col" className="px-5 py-3">Klinik</th>
                                <th scope="col" className="px-5 py-3">Status</th>
                                <th scope="col" className="px-5 py-3">Paket</th>
                                <th scope="col" className="px-5 py-3">Dibuat</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {tenants.map((tenant) => (
                                <tr key={tenant.id} className="align-top">
                                    <td className="px-5 py-4">
                                        <Link
                                            href={`/tenants/${tenant.slug}`}
                                            className="font-medium text-slate-900 underline-offset-4 hover:underline"
                                        >
                                            {tenant.name}
                                        </Link>
                                        <a
                                            href={tenant.url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="block truncate text-xs text-slate-500 hover:text-slate-700"
                                        >
                                            {tenant.url}
                                        </a>
                                    </td>
                                    <td className="px-5 py-4">
                                        <StatusBadge status={tenant.status} label={tenant.statusLabel} />
                                    </td>
                                    <td className="px-5 py-4 text-slate-600">{tenant.plan ?? "—"}</td>
                                    <td className="px-5 py-4 text-slate-600">
                                        {tenant.createdAt ? dateFormat.format(new Date(tenant.createdAt)) : "—"}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </VendorLayout>
    );
}
