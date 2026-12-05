/**
 * Cermin App\Support\Satusehat\MaskedName — HANYA untuk petunjuk di layar
 * ("nama cocok / belum cocok") sebelum petugas menekan Simpan. Keputusan
 * memasang nomor IHS selalu diambil server. Kalau aturan di sana berubah,
 * ubah juga di sini.
 */
const normalize = (word: string) => word.replace(/[^\p{L}\p{N}]/gu, "").toLocaleLowerCase("id-ID");

export function maskedNameMatches(masked: string | null, typed: string): boolean {
    if (!masked) return false;

    const maskedWords = masked.trim().split(/\s+/u).filter((w) => /[\p{L}\p{N}*]/u.test(w));
    const typedWords = typed.trim().split(/\s+/u).map(normalize).filter((w) => w !== "");

    if (maskedWords.length === 0 || maskedWords.length !== typedWords.length) return false;

    return maskedWords.every((word, i) => {
        const star = word.indexOf("*");
        if (star === -1) return typedWords[i] === normalize(word);

        return typedWords[i].startsWith(normalize(word.slice(0, star)));
    });
}
