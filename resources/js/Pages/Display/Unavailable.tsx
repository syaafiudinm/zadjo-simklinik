import { Head } from "@inertiajs/react";

/** Token tidak dikenal di klinik ini, atau sudah dicabut admin klinik. */
export default function DisplayUnavailable() {
    return (
        <div className="flex min-h-screen items-center justify-center bg-slate-950 p-10 text-center text-white">
            <Head title="Display tidak aktif" />
            <div className="max-w-2xl">
                <h1 className="text-4xl font-semibold">Display ini tidak aktif</h1>
                <p className="mt-4 text-xl text-slate-400">
                    Alamat display ini sudah dicabut atau tidak dikenal. Minta admin klinik membuat alamat display baru di
                    Pengaturan → Display ruang tunggu.
                </p>
            </div>
        </div>
    );
}
