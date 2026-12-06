import { Head, Link, router, usePoll } from "@inertiajs/react";
import { useState, type ReactNode } from "react";
import Button from "@/Components/ui/Button";
import AppShell from "@/Layouts/AppShell";
import { formatDate, formatTime } from "@/Lib/format";
import { useCan } from "@/Lib/permissions";
import { cn } from "@/Lib/utils";

interface Option {
    value: string;
    label: string;
}

interface PolyclinicTab {
    id: number;
    name: string;
    waiting: number;
    inProgress: number;
}

type Status = "waiting" | "called" | "serving" | "done" | "cancelled" | "no_show";

interface Entry {
    id: string;
    displayCode: string;
    status: { value: Status; label: string };
    priority: Option;
    allowedTransitions: Status[];
    issuedAt: string | null;
    calledAt: string | null;
    callCount: number;
    servingAt: string | null;
    finishedAt: string | null;
    handledBy: string | null;
    patient: { id: string; name: string; medicalRecordNumber: string; age: number | null; sex: string | null } | null;
}

interface Board {
    inProgress: Entry[];
    waiting: Entry[];
    finished: Entry[];
}

interface Props {
    queueDate: string;
    polyclinics: PolyclinicTab[];
    selectedPolyclinicId: number | null;
    queue: Board | null;
    priorities: Option[];
}

/**
 * Cukup cepat untuk dua petugas yang berbagi poli; setiap aksi tetap diputuskan
 * server dengan baris terkunci, jadi layar yang tertinggal beberapa detik
 * paling buruk menghasilkan pesan "sudah berubah", bukan panggilan ganda.
 */
const POLL_MS = 3000;

const STATUS_TONE: Record<Status, string> = {
    waiting: "bg-slate-100 text-slate-700 ring-slate-500/20",
    called: "bg-sky-50 text-sky-800 ring-sky-600/20",
    serving: "bg-emerald-50 text-emerald-800 ring-emerald-600/20",
    done: "bg-slate-50 text-slate-500 ring-slate-400/20",
    cancelled: "bg-slate-50 text-slate-500 ring-slate-400/20",
    no_show: "bg-amber-50 text-amber-800 ring-amber-600/20",
};

function Badge({ className, children }: { className: string; children: ReactNode }) {
    return (
        <span className={cn("inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset", className)}>
            {children}
        </span>
    );
}

function PriorityBadge({ priority }: { priority: Option }) {
    if (priority.value === "none") return null;
    const tone =
        priority.value === "emergency"
            ? "bg-rose-50 text-rose-700 ring-rose-600/30"
            : "bg-amber-50 text-amber-800 ring-amber-600/30";
    return <Badge className={tone}>{priority.label}</Badge>;
}

function PatientCell({ entry }: { entry: Entry }) {
    if (!entry.patient) return <span className="text-slate-400">—</span>;
    const p = entry.patient;
    return (
        <div>
            <Link href={`/patients/${p.id}`} className="font-medium text-slate-900 hover:underline">
                {p.name}
            </Link>
            <div className="text-xs text-slate-500">
                {p.medicalRecordNumber}
                {p.age !== null && ` · ${p.age} th`}
                {p.sex && ` · ${p.sex}`}
            </div>
        </div>
    );
}

export default function QueueIndex({ queueDate, polyclinics, selectedPolyclinicId, queue, priorities }: Props) {
    const can = useCan();
    const canUpdate = can("queue.update");
    const [busy, setBusy] = useState<string | null>(null);

    // Header penanda: polling tidak dihitung sebagai aktivitas pengguna, jadi
    // layar yang ditinggal terbuka tetap logout saat idle (FR-M21.6).
    usePoll(POLL_MS, { only: ["queue", "polyclinics", "queueDate"], headers: { "X-Passive-Refresh": "1" } });

    const send = (key: string, method: "post" | "patch", url: string, data: Record<string, string> = {}) => {
        setBusy(key);
        router[method](url, data, {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setBusy(null),
        });
    };

    const transition = (entry: Entry, to: Status) => {
        if (to === "cancelled" && !window.confirm(`Batalkan antrian ${entry.displayCode}? Nomor ini tidak bisa dipakai lagi.`)) {
            return;
        }
        send(`${entry.id}:${to}`, "post", `/queue-entries/${entry.id}/transition`, { to });
    };

    const selected = polyclinics.find((p) => p.id === selectedPolyclinicId) ?? null;
    const next = queue?.waiting[0] ?? null;

    const action = (entry: Entry, to: Status, label: string, variant: "primary" | "secondary" | "ghost" = "secondary") =>
        canUpdate && entry.allowedTransitions.includes(to) ? (
            <Button
                key={to}
                variant={variant}
                className="px-3 py-1.5 text-xs"
                disabled={busy !== null}
                onClick={() => transition(entry, to)}
            >
                {label}
            </Button>
        ) : null;

    return (
        <AppShell title="Antrian" subtitle={`${formatDate(queueDate)} · diperbarui otomatis`}>
            <Head title="Antrian" />

            {polyclinics.length === 0 ? (
                <p className="rounded-lg border border-slate-200 bg-white p-5 text-sm text-slate-600">
                    Belum ada poli aktif. Admin klinik dapat menambahkannya di pengaturan poli.
                </p>
            ) : (
                <div className="space-y-6">
                    <nav aria-label="Poli" className="flex flex-wrap gap-2">
                        {polyclinics.map((p) => (
                            <Link
                                key={p.id}
                                href={`/queue?polyclinic=${p.id}`}
                                preserveScroll
                                className={cn(
                                    "inline-flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm",
                                    p.id === selectedPolyclinicId
                                        ? "border-slate-900 bg-slate-900 text-white"
                                        : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50",
                                )}
                            >
                                {p.name}
                                <span
                                    className={cn(
                                        "rounded-full px-1.5 text-xs",
                                        p.id === selectedPolyclinicId ? "bg-white/20" : "bg-slate-100",
                                    )}
                                    title="Menunggu"
                                >
                                    {p.waiting}
                                </span>
                            </Link>
                        ))}
                    </nav>

                    {queue && selected && (
                        <>
                            <section className="rounded-lg border border-slate-200 bg-white p-5">
                                <div className="flex flex-wrap items-center justify-between gap-4">
                                    <div>
                                        <h2 className="text-base font-semibold">Sedang dipanggil &amp; dilayani</h2>
                                        <p className="text-sm text-slate-500">
                                            {next
                                                ? `Berikutnya: ${next.displayCode}${next.priority.value !== "none" ? ` (${next.priority.label})` : ""}`
                                                : "Tidak ada yang menunggu."}
                                        </p>
                                    </div>
                                    {canUpdate && (
                                        <Button
                                            disabled={busy !== null || !next}
                                            onClick={() => send("call-next", "post", `/queue/${selected.id}/call-next`)}
                                        >
                                            {busy === "call-next" ? "Memanggil…" : "Panggil berikutnya"}
                                        </Button>
                                    )}
                                </div>

                                {queue.inProgress.length === 0 ? (
                                    <p className="mt-4 text-sm text-slate-500">Belum ada pasien yang dipanggil.</p>
                                ) : (
                                    <ul className="mt-4 divide-y divide-slate-100">
                                        {queue.inProgress.map((e) => (
                                            <li key={e.id} className="flex flex-wrap items-center gap-4 py-3">
                                                <span className="w-20 font-mono text-2xl font-semibold">{e.displayCode}</span>
                                                <div className="min-w-48 flex-1">
                                                    <PatientCell entry={e} />
                                                </div>
                                                <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                                    <Badge className={STATUS_TONE[e.status.value]}>{e.status.label}</Badge>
                                                    <PriorityBadge priority={e.priority} />
                                                    {e.status.value === "called" && e.calledAt && (
                                                        <span>
                                                            {formatTime(e.calledAt)}
                                                            {e.callCount > 1 && ` · dipanggil ${e.callCount}×`}
                                                        </span>
                                                    )}
                                                    {e.status.value === "serving" && e.servingAt && <span>sejak {formatTime(e.servingAt)}</span>}
                                                    {e.handledBy && <span>· {e.handledBy}</span>}
                                                </div>
                                                <div className="flex flex-wrap gap-2">
                                                    {canUpdate && e.status.value === "called" && (
                                                        <Button
                                                            variant="secondary"
                                                            className="px-3 py-1.5 text-xs"
                                                            disabled={busy !== null}
                                                            onClick={() => send(`${e.id}:recall`, "post", `/queue-entries/${e.id}/recall`)}
                                                        >
                                                            Panggil ulang
                                                        </Button>
                                                    )}
                                                    {action(e, "serving", "Layani", "primary")}
                                                    {action(e, "done", "Selesai", "primary")}
                                                    {action(e, "no_show", "Tidak hadir")}
                                                    {action(e, "cancelled", "Batal", "ghost")}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>

                            <section className="rounded-lg border border-slate-200 bg-white p-5">
                                <h2 className="text-base font-semibold">Menunggu ({queue.waiting.length})</h2>
                                <p className="mt-1 text-sm text-slate-500">
                                    Urutan panggil: gawat darurat, lalu lansia / ibu hamil / disabilitas, lalu nomor urut.
                                </p>
                                {queue.waiting.length === 0 ? (
                                    <p className="mt-4 text-sm text-slate-500">Tidak ada pasien yang menunggu.</p>
                                ) : (
                                    <table className="mt-4 w-full text-left text-sm">
                                        <thead className="text-xs text-slate-500 uppercase">
                                            <tr>
                                                <th className="py-2 pr-4 font-medium">Nomor</th>
                                                <th className="py-2 pr-4 font-medium">Pasien</th>
                                                <th className="py-2 pr-4 font-medium">Prioritas</th>
                                                <th className="py-2 pr-4 font-medium">Ambil nomor</th>
                                                <th className="py-2 font-medium" />
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {queue.waiting.map((e) => (
                                                <tr key={e.id}>
                                                    <td className="py-2 pr-4 font-mono font-semibold">{e.displayCode}</td>
                                                    <td className="py-2 pr-4">
                                                        <PatientCell entry={e} />
                                                    </td>
                                                    <td className="py-2 pr-4">
                                                        {canUpdate ? (
                                                            <select
                                                                aria-label={`Prioritas ${e.displayCode}`}
                                                                value={e.priority.value}
                                                                disabled={busy !== null}
                                                                onChange={(ev) =>
                                                                    send(`${e.id}:priority`, "patch", `/queue-entries/${e.id}/priority`, {
                                                                        priority: ev.target.value,
                                                                    })
                                                                }
                                                                className={cn(
                                                                    "rounded-md border-slate-300 py-1 text-sm",
                                                                    e.priority.value === "emergency" && "text-rose-700",
                                                                )}
                                                            >
                                                                {priorities.map((p) => (
                                                                    <option key={p.value} value={p.value}>
                                                                        {p.label}
                                                                    </option>
                                                                ))}
                                                            </select>
                                                        ) : (
                                                            <PriorityBadge priority={e.priority} />
                                                        )}
                                                    </td>
                                                    <td className="py-2 pr-4 text-slate-500">{e.issuedAt ? formatTime(e.issuedAt) : "—"}</td>
                                                    <td className="py-2 text-right">{action(e, "cancelled", "Batal", "ghost")}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                            </section>

                            {queue.finished.length > 0 && (
                                <section className="rounded-lg border border-slate-200 bg-white p-5">
                                    <h2 className="text-base font-semibold">Selesai hari ini</h2>
                                    <ul className="mt-3 divide-y divide-slate-100 text-sm">
                                        {queue.finished.map((e) => (
                                            <li key={e.id} className="flex flex-wrap items-center gap-4 py-2">
                                                <span className="w-16 font-mono">{e.displayCode}</span>
                                                <span className="min-w-48 flex-1">{e.patient?.name ?? "—"}</span>
                                                <Badge className={STATUS_TONE[e.status.value]}>{e.status.label}</Badge>
                                                <span className="text-xs text-slate-500">{e.finishedAt ? formatTime(e.finishedAt) : ""}</span>
                                                {/* Pasien yang tadi tidak ada sering datang belakangan: kembali dengan nomor yang sama. */}
                                                {action(e, "waiting", "Kembali menunggu")}
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            )}
                        </>
                    )}
                </div>
            )}
        </AppShell>
    );
}
