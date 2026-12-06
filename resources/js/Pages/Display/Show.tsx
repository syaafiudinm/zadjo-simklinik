import { Head, usePoll } from "@inertiajs/react";
import { useCallback, useEffect, useRef, useState } from "react";
import { cn } from "@/Lib/utils";

/*
 * Display ruang tunggu (S2-09). Dilihat semua orang di ruang tunggu: hanya
 * kode nomor dan poli, tidak pernah nama pasien — server pun tidak
 * mengirimkannya.
 */

interface PolyclinicBoard {
    id: number;
    name: string;
    current: { displayCode: string; status: "called" | "serving" } | null;
    next: string[];
}

interface Announcement {
    /** Berubah setiap kali dipanggil (ulang). */
    key: string;
    displayCode: string;
    polyclinic: string;
    calledAt: string;
}

interface Props {
    clinic: string;
    display: string;
    board: { polyclinics: PolyclinicBoard[]; announcements: Announcement[] };
}

/** AC M2: lag tampilan < 3 detik. */
const POLL_MS = 2000;

/** Lama sorotan nomor yang baru dipanggil. */
const HIGHLIGHT_MS = 12_000;

/** "A-007" → "A, 7": mesin suara membaca "tujuh", bukan "nol nol tujuh". */
export function spokenCode(code: string): string {
    const [prefix, number] = code.split("-");
    return number === undefined ? code : `${prefix}, ${Number(number)}`;
}

export function announcementText(a: Pick<Announcement, "displayCode" | "polyclinic">): string {
    return `Nomor antrian ${spokenCode(a.displayCode)}, silakan ke ${a.polyclinic}`;
}

function indonesianVoice(): SpeechSynthesisVoice | null {
    if (typeof window === "undefined" || !("speechSynthesis" in window)) return null;
    return window.speechSynthesis.getVoices().find((v) => v.lang.toLowerCase().replace("_", "-").startsWith("id")) ?? null;
}

/** Dua nada pendek. Dipakai sebelum setiap pengumuman, dan sendirian kalau suara id-ID tidak ada. */
function chime(ctx: AudioContext): Promise<void> {
    const notes = [659.25, 523.25]; // E5, C5
    const start = ctx.currentTime + 0.05;

    notes.forEach((freq, i) => {
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        const t = start + i * 0.45;
        osc.type = "sine";
        osc.frequency.value = freq;
        gain.gain.setValueAtTime(0, t);
        gain.gain.linearRampToValueAtTime(0.35, t + 0.03);
        gain.gain.exponentialRampToValueAtTime(0.001, t + 0.9);
        osc.connect(gain).connect(ctx.destination);
        osc.start(t);
        osc.stop(t + 0.95);
    });

    return new Promise((resolve) => window.setTimeout(resolve, 1400));
}

function speak(text: string, voice: SpeechSynthesisVoice): Promise<void> {
    return new Promise((resolve) => {
        const utterance = new SpeechSynthesisUtterance(text);
        utterance.voice = voice;
        utterance.lang = voice.lang;
        utterance.rate = 0.9;
        utterance.onend = () => resolve();
        utterance.onerror = () => resolve();
        window.speechSynthesis.speak(utterance);
        // Sebagian browser TV tidak pernah memanggil onend.
        window.setTimeout(resolve, 8000);
    });
}

function Clock() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(timer);
    }, []);

    return (
        <span className="tabular-nums">
            {now.toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit" })}
        </span>
    );
}

export default function DisplayShow({ clinic, display, board }: Props) {
    usePoll(POLL_MS, { only: ["board"] });

    const [soundOn, setSoundOn] = useState(false);
    const [voice, setVoice] = useState<SpeechSynthesisVoice | null>(null);
    const [highlight, setHighlight] = useState<Announcement | null>(null);

    // Panggilan yang sudah tampil saat layar dibuka tidak diumumkan ulang.
    const seen = useRef<Set<string> | null>(null);
    const queue = useRef<Announcement[]>([]);
    const playing = useRef(false);
    const audio = useRef<AudioContext | null>(null);

    useEffect(() => {
        if (!("speechSynthesis" in window)) return;
        const load = () => setVoice(indonesianVoice());
        load();
        window.speechSynthesis.addEventListener("voiceschanged", load);
        return () => window.speechSynthesis.removeEventListener("voiceschanged", load);
    }, []);

    const playQueue = useCallback(async () => {
        if (playing.current) return;
        playing.current = true;

        while (queue.current.length > 0) {
            const next = queue.current.shift()!;
            setHighlight(next);
            if (soundOn && audio.current) {
                await chime(audio.current);
                if (voice) await speak(announcementText(next), voice);
            } else {
                await new Promise((r) => window.setTimeout(r, 1500));
            }
        }

        playing.current = false;
    }, [soundOn, voice]);

    useEffect(() => {
        const keys = board.announcements.map((a) => a.key);

        if (seen.current === null) {
            seen.current = new Set(keys);
            return;
        }

        const fresh = board.announcements.filter((a) => !seen.current!.has(a.key));
        fresh.forEach((a) => seen.current!.add(a.key));

        if (fresh.length > 0) {
            queue.current.push(...fresh);
            void playQueue();
        }
    }, [board.announcements, playQueue]);

    useEffect(() => {
        if (!highlight) return;
        const timer = window.setTimeout(() => setHighlight(null), HIGHLIGHT_MS);
        return () => window.clearTimeout(timer);
    }, [highlight]);

    // Browser memblokir audio sebelum ada interaksi: satu klik membuka kunci
    // AudioContext dan mesin suara, sekaligus masuk layar penuh.
    const enableSound = () => {
        audio.current = new AudioContext();
        void audio.current.resume();
        if ("speechSynthesis" in window) {
            window.speechSynthesis.speak(new SpeechSynthesisUtterance(""));
            setVoice(indonesianVoice());
        }
        setSoundOn(true);
        void document.documentElement.requestFullscreen?.().catch(() => undefined);
        void chime(audio.current);
    };

    const polis = board.polyclinics;

    return (
        <div className="flex min-h-screen flex-col bg-slate-950 text-white">
            <Head title={`Antrian — ${clinic}`} />

            <header className="flex items-center justify-between px-10 py-6">
                <div>
                    <h1 className="text-4xl font-semibold">{clinic}</h1>
                    <p className="text-lg text-slate-400">Antrian hari ini</p>
                </div>
                <div className="text-right">
                    <div className="text-5xl font-semibold">
                        <Clock />
                    </div>
                    <p className="text-sm text-slate-500">{display}</p>
                </div>
            </header>

            {highlight && (
                <div role="status" aria-live="assertive" className="mx-10 mb-6 rounded-2xl bg-amber-400 px-10 py-8 text-slate-950">
                    <p className="text-3xl font-medium">Nomor antrian</p>
                    <p className="font-mono text-[9rem] leading-none font-bold">{highlight.displayCode}</p>
                    <p className="mt-2 text-4xl font-semibold">silakan ke {highlight.polyclinic}</p>
                </div>
            )}

            <main
                className={cn(
                    "grid flex-1 gap-6 px-10 pb-10",
                    polis.length <= 1 ? "grid-cols-1" : polis.length <= 4 ? "grid-cols-2" : "grid-cols-3",
                )}
            >
                {polis.map((p) => (
                    <section key={p.id} className="flex flex-col rounded-2xl bg-slate-900 p-8">
                        <h2 className="text-3xl font-semibold text-slate-200">{p.name}</h2>
                        <div className="flex flex-1 flex-col items-center justify-center py-6">
                            {p.current ? (
                                <>
                                    <span
                                        className={cn(
                                            "font-mono text-8xl font-bold",
                                            p.current.status === "called" ? "text-amber-300" : "text-white",
                                        )}
                                    >
                                        {p.current.displayCode}
                                    </span>
                                    <span className="mt-3 text-2xl text-slate-400">
                                        {p.current.status === "called" ? "Dipanggil" : "Sedang dilayani"}
                                    </span>
                                </>
                            ) : (
                                <span className="text-3xl text-slate-500">Belum ada panggilan</span>
                            )}
                        </div>
                        <div>
                            <p className="text-lg text-slate-400">Berikutnya</p>
                            <p className="mt-1 font-mono text-3xl text-slate-200">
                                {p.next.length > 0 ? p.next.join("  ·  ") : "—"}
                            </p>
                        </div>
                    </section>
                ))}
            </main>

            {!soundOn && (
                <button
                    type="button"
                    onClick={enableSound}
                    className="fixed right-6 bottom-6 rounded-xl bg-white px-6 py-4 text-xl font-semibold text-slate-950 shadow-lg"
                >
                    Aktifkan suara &amp; layar penuh
                </button>
            )}
            {soundOn && !voice && (
                <p className="fixed right-6 bottom-6 text-sm text-slate-500">
                    Suara bahasa Indonesia tidak tersedia di browser ini — memakai bunyi.
                </p>
            )}
        </div>
    );
}
