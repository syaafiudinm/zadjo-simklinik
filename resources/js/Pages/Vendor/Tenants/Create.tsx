import { Head, Link, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import Button from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/Field";
import VendorLayout from "@/Layouts/VendorLayout";

interface Props {
    centralDomain: string;
    defaultPlan: string;
}

export default function TenantsCreate({ centralDomain, defaultPlan }: Props) {
    const form = useForm({ name: "", slug: "", admin_email: "", admin_name: "", plan: defaultPlan });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/tenants");
    };

    return (
        <VendorLayout
            title="Klinik baru"
            subtitle="Membuat database, user MySQL, data awal, dan akun admin klinik. Admin menerima email undangan untuk menetapkan password sendiri."
        >
            <Head title="Klinik baru" />

            <form onSubmit={submit} className="max-w-lg space-y-5 rounded-lg border border-slate-200 bg-white p-6">
                <TextField
                    label="Nama klinik"
                    required
                    autoFocus
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={form.errors.name}
                />
                <TextField
                    label="Slug (subdomain)"
                    required
                    value={form.data.slug}
                    onChange={(e) => form.setData("slug", e.target.value.toLowerCase())}
                    error={form.errors.slug}
                    hint={
                        <>
                            Alamat klinik: <span className="font-mono">{form.data.slug || "nama-klinik"}.{centralDomain}</span>.
                            Huruf kecil, angka, dan tanda hubung. Tidak dapat diubah setelah dibuat.
                        </>
                    }
                />
                <TextField
                    label="Email admin klinik"
                    type="email"
                    required
                    value={form.data.admin_email}
                    onChange={(e) => form.setData("admin_email", e.target.value)}
                    error={form.errors.admin_email}
                    hint="Menerima undangan untuk menetapkan password. Vendor tidak pernah mengetahui password admin."
                />
                <TextField
                    label="Nama admin (opsional)"
                    value={form.data.admin_name}
                    onChange={(e) => form.setData("admin_name", e.target.value)}
                    error={form.errors.admin_name}
                    hint={`Bawaan: "Admin ${form.data.name || "<nama klinik>"}".`}
                />
                <TextField
                    label="Paket"
                    value={form.data.plan}
                    onChange={(e) => form.setData("plan", e.target.value)}
                    error={form.errors.plan}
                />

                <div className="flex items-center gap-3 pt-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? "Mendaftarkan…" : "Daftarkan klinik"}
                    </Button>
                    <Link href="/tenants" className="text-sm text-slate-600 hover:text-slate-900">
                        Batal
                    </Link>
                </div>
            </form>
        </VendorLayout>
    );
}
