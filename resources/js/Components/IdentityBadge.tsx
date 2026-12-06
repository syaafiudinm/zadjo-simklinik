import { cn } from "@/Lib/utils";

export interface IdentityStatus {
    value: "verified" | "ihs_pending" | "temporary";
    label: string;
    pendingReason: string | null;
    pendingReasonCode: string | null;
    /** Pencarian ulang otomatis tidak akan menyelesaikannya; perlu ditinjau petugas. */
    needsReview: boolean;
}

const styles: Record<IdentityStatus["value"], string> = {
    verified: "bg-emerald-50 text-emerald-700 ring-emerald-600/20",
    ihs_pending: "bg-amber-50 text-amber-800 ring-amber-600/20",
    temporary: "bg-slate-100 text-slate-700 ring-slate-500/20",
};

export default function IdentityBadge({ status, showReason = false }: { status: IdentityStatus; showReason?: boolean }) {
    return (
        <span className="inline-flex flex-col items-start gap-0.5">
            <span
                className={cn(
                    "inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset",
                    styles[status.value],
                    status.needsReview && "ring-rose-600/30",
                )}
            >
                {status.label}
                {status.needsReview && <span className="ml-1 text-rose-700">· perlu ditinjau</span>}
            </span>
            {showReason && status.pendingReason && <span className="text-xs text-slate-500">{status.pendingReason}</span>}
        </span>
    );
}
