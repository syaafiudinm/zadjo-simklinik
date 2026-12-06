const longDate = new Intl.DateTimeFormat("id-ID", { dateStyle: "long" });
const dateTime = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeStyle: "short" });
const time = new Intl.DateTimeFormat("id-ID", { timeStyle: "short" });

/** Tanggal kalender "YYYY-MM-DD" (tanggal lahir). Dibaca sebagai tanggal lokal, bukan UTC. */
export const formatDate = (iso: string) => longDate.format(new Date(`${iso}T00:00:00`));

/** Cap waktu ISO 8601 dari server. */
export const formatDateTime = (iso: string) => dateTime.format(new Date(iso));

/** Jam saja ("08.15") dari cap waktu ISO 8601 — untuk kejadian hari ini. */
export const formatTime = (iso: string) => time.format(new Date(iso));
