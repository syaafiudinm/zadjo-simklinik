import { Head } from "@inertiajs/react";

/**
 * Landing page publik di domain pusat. Sengaja tidak menampilkan daftar
 * klinik: registry tenant hanya untuk operator, di panel vendor.
 */
export default function Home() {
    return (
        <div className="flex min-h-screen items-center justify-center bg-slate-50 px-6">
            <Head title="Beranda" />
            <div className="max-w-md text-center">
                <h1 className="text-2xl font-semibold tracking-tight text-slate-900">SIMKlinik</h1>
                <p className="mt-3 text-sm text-slate-600">
                    Rekam medis elektronik untuk klinik. Petugas klinik masuk melalui alamat
                    klinik masing-masing, misalnya <span className="font-medium">nama-klinik.simklinik.id</span>.
                </p>
            </div>
        </div>
    );
}
