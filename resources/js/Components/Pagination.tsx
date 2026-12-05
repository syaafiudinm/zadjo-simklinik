import { Link } from "@inertiajs/react";
import { cn } from "@/Lib/utils";

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

/** Bentuk `LengthAwarePaginator` Laravel setelah diserialisasi. */
export interface Paginated<T> {
    data: T[];
    links: PaginationLink[];
    total: number;
    from: number | null;
    to: number | null;
}

/** Label dari Laravel memuat entitas HTML (`&laquo; Sebelumnya`), jadi dirender sebagai HTML. */
export default function Pagination({ links }: { links: PaginationLink[] }) {
    if (links.length <= 3) return null;

    return (
        <nav className="mt-4 flex flex-wrap gap-1" aria-label="Halaman">
            {links.map((link, index) =>
                link.url ? (
                    <Link
                        key={index}
                        href={link.url}
                        preserveScroll
                        className={cn(
                            "rounded-md px-3 py-1.5 text-sm",
                            link.active ? "bg-slate-900 text-white" : "text-slate-600 hover:bg-slate-100",
                        )}
                        dangerouslySetInnerHTML={{ __html: link.label }}
                    />
                ) : (
                    <span key={index} className="px-3 py-1.5 text-sm text-slate-300" dangerouslySetInnerHTML={{ __html: link.label }} />
                ),
            )}
        </nav>
    );
}
