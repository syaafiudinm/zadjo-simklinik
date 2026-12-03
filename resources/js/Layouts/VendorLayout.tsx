import { Link, router, usePage } from "@inertiajs/react";
import type { PropsWithChildren, ReactNode } from "react";
import Flash from "@/Components/Flash";
import { useIdleLogout } from "@/Lib/useIdleLogout";
import { cn } from "@/Lib/utils";
import type { SharedProps } from "@/types";

/**
 * Kerangka panel vendor (admin.<domain>). Terpisah dari AppShell klinik:
 * navigasinya bukan berbasis permission klinik, dan tidak pernah memuat
 * banner atau identitas tenant.
 */
export default function VendorLayout({
    title,
    subtitle,
    actions,
    children,
}: PropsWithChildren<{ title: string; subtitle?: ReactNode; actions?: ReactNode }>) {
    const { vendor } = usePage<SharedProps>().props;
    const currentPath = typeof window !== "undefined" ? window.location.pathname : "/";

    useIdleLogout(vendor?.idleTimeoutMinutes, Boolean(vendor));

    return (
        <div className="min-h-screen bg-slate-50 text-slate-900">
            {vendor && (
                <header className="border-b border-slate-800 bg-slate-900 text-slate-100">
                    <div className="mx-auto flex max-w-5xl items-center justify-between gap-6 px-6 py-3">
                        <div className="flex items-center gap-6">
                            <span className="text-sm font-semibold">
                                SIMKlinik <span className="font-normal text-slate-400">· Panel vendor</span>
                            </span>
                            <nav className="flex gap-1">
                                <Link
                                    href="/tenants"
                                    className={cn(
                                        "rounded-md px-3 py-1.5 text-sm",
                                        currentPath.startsWith("/tenants")
                                            ? "bg-slate-800 font-medium text-white"
                                            : "text-slate-300 hover:text-white",
                                    )}
                                >
                                    Klinik
                                </Link>
                                {/* Horizon bukan halaman Inertia: tautan biasa, bukan <Link>. */}
                                <a href="/horizon" className="rounded-md px-3 py-1.5 text-sm text-slate-300 hover:text-white">
                                    Antrian
                                </a>
                            </nav>
                        </div>
                        <div className="flex items-center gap-3 text-sm">
                            <span className="text-right leading-tight">
                                <span className="block font-medium">{vendor.name}</span>
                                <span className="block text-xs text-slate-400">{vendor.email}</span>
                            </span>
                            <button
                                type="button"
                                onClick={() => router.post("/logout")}
                                className="rounded-md px-3 py-1.5 text-slate-300 hover:bg-slate-800 hover:text-white"
                            >
                                Keluar
                            </button>
                        </div>
                    </div>
                </header>
            )}

            <main className="mx-auto max-w-5xl px-6 py-10">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
                        {subtitle && <p className="mt-2 text-sm text-slate-600">{subtitle}</p>}
                    </div>
                    {actions}
                </div>
                <div className="mt-6 empty:hidden">
                    <Flash />
                </div>
                <div className="mt-8">{children}</div>
            </main>
        </div>
    );
}
