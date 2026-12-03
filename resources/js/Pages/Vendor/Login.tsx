import { Head, useForm, usePage } from "@inertiajs/react";
import type { FormEvent } from "react";
import Button from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/Field";
import type { SharedProps } from "@/types";

export default function VendorLogin() {
    const { flash } = usePage<SharedProps>().props;
    const form = useForm({ email: "", password: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/login", { onFinish: () => form.reset("password") });
    };

    return (
        <div className="flex min-h-screen flex-col items-center justify-center bg-slate-900 px-6 py-12">
            <Head title="Masuk panel vendor" />
            <div className="w-full max-w-sm">
                <p className="text-center text-sm font-medium text-slate-400">SIMKlinik · Panel vendor</p>
                <h1 className="mt-1 text-center text-2xl font-semibold tracking-tight text-white">Masuk</h1>

                <div className="mt-8 rounded-lg bg-white p-6 shadow-sm">
                    {flash.status && (
                        <p role="status" className="mb-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                            {flash.status}
                        </p>
                    )}

                    <form onSubmit={submit} className="space-y-4">
                        <TextField
                            label="Email"
                            type="email"
                            autoComplete="username"
                            autoFocus
                            required
                            value={form.data.email}
                            onChange={(e) => form.setData("email", e.target.value)}
                            error={form.errors.email}
                        />
                        <TextField
                            label="Password"
                            type="password"
                            autoComplete="current-password"
                            required
                            value={form.data.password}
                            onChange={(e) => form.setData("password", e.target.value)}
                            error={form.errors.password}
                        />

                        <Button type="submit" className="w-full" disabled={form.processing}>
                            {form.processing ? "Memeriksa…" : "Masuk"}
                        </Button>
                    </form>
                </div>

                <p className="mt-6 text-center text-xs text-slate-400">
                    Khusus operator vendor. Staf klinik masuk melalui alamat klinik masing-masing.
                </p>
            </div>
        </div>
    );
}
