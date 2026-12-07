# Sprint 2 — Pendaftaran, Antrian & Jalur SATUSEHAT
## SIM Klinik SaaS · Fase F1 (bagian 1 dari 2)

| | |
|---|---|
| **Durasi** | 2 minggu (10 hari kerja) |
| **Kapasitas asumsi** | 40 jam (~4 jam/hari, developer tunggal) |
| **Fase PRD** | F1 — Alur Inti: M1, M2, sebagian M0 (kredensial & token), sebagian M21/M22 |
| **Lingkungan** | **Lokal + CI saja.** Tidak butuh server — lihat §2 |
| **Prasyarat** | S1-10 (panel vendor) sudah di `main` |

---

## 1. Sprint Goal

> **Petugas pendaftaran bisa mendaftarkan pasien dengan NIK — data terisi otomatis dari SATUSEHAT sandbox kalau ditemukan, tetap bisa disimpan kalau SATUSEHAT mati — lalu memberinya nomor antrian poli, dan pasien itu dipanggil di layar ruang tunggu. Kredensial SATUSEHAT klinik A tidak pernah bisa terpakai untuk klinik B.**

Fase F1 di PRD terlalu besar untuk satu sprint (M0, M1, M2, M3 dengan integrasi SATUSEHAT), jadi dibelah dua:

| Sprint | Isi | Kriteria selesai |
|---|---|---|
| **Sprint 2 (ini)** | Jalur SATUSEHAT (kredensial, token, klien, arsip payload) · Pasien (M1) · Antrian (M2) | Skrip demo §7 |
| **Sprint 3** | Onboarding `Location` & `Practitioner` (sisa M0) · Encounter (M3) · pipeline sinkron + dashboard tertunda | Kriteria F1 PRD: Encounter terkirim ke SATUSEHAT staging |

**Kenapa urutannya begini:** Patient lookup adalah panggilan SATUSEHAT paling sederhana: satu GET, tanpa ketergantungan IHS ID lain. Lookup ini dipakai untuk membangun dan membuktikan seluruh pipa integrasi: kredensial per klinik, token, retry, arsip, dan isolasi. Saat Encounter (yang butuh IHS ID pasien, dokter, *dan* lokasi) datang di Sprint 3, pipanya sudah teruji.

---

## 2. Perlu Server Staging Dulu? — Tidak, untuk Sprint Ini

**Keputusan: Sprint 2 dan Sprint 3 dikerjakan di lokal + GitHub Actions, tanpa membeli server.**

| Kebutuhan sprint | Butuh server? | Alasan |
|---|---|---|
| Mengembangkan & menguji fitur | Tidak | `make dev` + Docker sudah lengkap; CI menjalankan suite di lingkungan bersih |
| Memanggil SATUSEHAT sandbox | Tidak*, verifikasi di hari 1 | Alurnya `client_credentials` server-ke-server: kita yang memanggil SATUSEHAT, SATUSEHAT tidak pernah memanggil kita. Laptop cukup, **kecuali** ternyata sandbox mewajibkan whitelist IP — itu dibuktikan di S2-00 |
| Demo ke calon klinik | Tidak | Demo tatap muka dari laptop (target klinik di Makassar), dengan data dummy |
| Data pasien sungguhan | **Ya — dan dilarang sebelum itu** | Lihat di bawah |

**Kapan server wajib ada:** sebelum **satu pun data pasien sungguhan** masuk ke sistem, yaitu saat pilot design partner. Menurut PRD itu setelah F0–F2 selesai, sekitar Sprint 5. Server itu juga harus sudah memenuhi syarat produksi, bukan sekadar staging: berlokasi di Indonesia (PRD §8.4), TLS, backup terenkripsi di lokasi terpisah (FR-M22.6), dan 2FA admin.

**Opsi tanpa beli yang sengaja *tidak* dipakai:**

| Opsi | Kenapa tidak |
|---|---|
| Tunnel dari laptop (Cloudflare Tunnel, ngrok) untuk demo jarak jauh | Membuka mesin dev ke internet; wildcard subdomain per klinik butuh domain sendiri dan konfigurasi tambahan; tidak menambah apa pun yang tidak bisa didapat dari demo tatap muka |
| Free tier cloud luar negeri | Lokasi data di luar Indonesia, akun bisa direklamasi sewaktu-waktu, dan memberi rasa "sudah siap produksi" yang palsu |

**Aturan yang membuat opsi ini minim risiko — tidak bisa ditawar:**
1. Hanya data dummy di lokal dan di SATUSEHAT **sandbox**. NIK uji memakai data uji dari dokumentasi SATUSEHAT, bukan NIK keluarga atau teman.
2. Kredensial sandbox hanya di `.env` lokal / tabel kredensial terenkripsi, tidak pernah di repo (repo ini publik).
3. Toggle environment SATUSEHAT tetap `staging` (FR-M0.5). Kredensial production tidak dimasukkan ke laptop.

### Spek minimum saat server dibutuhkan (untuk anggaran, bukan untuk dibeli sekarang)

| | Staging (data dummy) | Produksi pilot (1–3 klinik) |
|---|---|---|
| CPU / RAM | 2 vCPU / **4 GB** | 4 vCPU / 8 GB |
| Disk | 50 GB SSD | 100 GB SSD + backup di lokasi terpisah |
| OS | Ubuntu 24.04 LTS | sama |
| Lokasi | Data center di Indonesia | **Wajib** di Indonesia |
| Lainnya | Domain `.id` + DNS Cloudflare (gratis) untuk sertifikat wildcard DNS-01 | + penyimpanan backup terenkripsi, monitoring koneksi MySQL |

**Kenapa 4 GB, bukan 2 GB:** satu mesin menjalankan MySQL 8.4 (buffer pool + overhead per database tenant), Redis, PHP-FPM, dan worker Horizon. Provisioning tenant menjalankan migrasi di worker. 2 GB masih bisa dengan swap, tetapi provisioning dan request klinik akan saling berebut memori, dan gejalanya error acak yang sulit dilacak. Build frontend dijalankan di CI, bukan di server, supaya RAM tidak dipakai Vite.

Harga berubah-ubah; bandingkan VPS lokal (misalnya Biznet Gio, yang disebut PRD §13) saat anggaran siap. Kalau pilot nanti, staging dan produksi bisa dimulai dari satu mesin produksi dengan dua environment terpisah, lalu dipecah setelah ada pemasukan.

---

## 3. Yang TIDAK Masuk Sprint Ini

- **Encounter (M3) dan semua pengiriman data klinis ke SATUSEHAT** — Sprint 3
- **Onboarding `Location` / `Practitioner`, wizard M0 lengkap** — Sprint 3
- **Aturan "dokter hanya melihat pasiennya sendiri" + break-glass (FR-M21.4)** — Sprint 3, karena butuh Encounter untuk tahu siapa melayani siapa
- **Merge pasien duplikat (FR-M1.7)** — sprint ini hanya *mendeteksi* duplikat
- **Tanda tangan digital consent** — sprint ini mencatat consent dengan metode dan versi teks
- **Estimasi waktu tunggu (FR-M2.6)** — butuh data 7 hari layanan yang belum ada
- **Deploy / S1-11, 2FA, enkripsi arsip ekspor** — masuk paket "Pra-Pilot" sebelum data sungguhan (§10)
- **BPJS** — F4

---

## 4. Definition of Done

Sama dengan Sprint 1, ditambah dua butir khusus integrasi:

1. Kode ter-commit dengan pesan yang menjelaskan *kenapa*
2. Ada minimal satu test yang gagal kalau perilakunya rusak
3. Jalan dari `git clone` + `make setup`, **tanpa kredensial SATUSEHAT** (pakai fake)
4. Tidak menambah warning atau error baru di log
5. Menyentuh data tenant → ada test isolasi di `TenantIsolationTest`
6. **Tabel klinis baru** terdaftar di `database_grants` tanpa `DELETE`, di commit yang sama dengan migrasinya (ARCHITECTURE §7.4)
7. **Setiap panggilan SATUSEHAT** lewat satu klien, punya timeout eksplisit, dan **tidak pernah memblokir UI** lebih dari batas yang ditetapkan

---

## 5. Backlog Sprint

| ID | Task | Est. | Prioritas |
|---|---|---|---|
| **S2-00** | Spike: akun & kredensial sandbox SATUSEHAT | 1j | Must · hari 1 |
| **S2-01** | Kredensial SATUSEHAT per klinik + token OAuth2 | 4j | Must |
| **S2-02** | Klien SATUSEHAT: timeout, retry, arsip payload, fake | 4j | Must |
| **S2-03** | Skema pasien, parser NIK, nomor rekam medis | 5j | Must |
| **S2-04** | Form pendaftaran + lookup NIK + duplikat + consent | 5j | Must |
| **S2-05** | Pencarian & detail pasien, audit akses baca | 3j | Must |
| **S2-06** | Antrian: skema, penomoran atomik, status | 4j | Must |
| **S2-07** | Layar petugas: panggil, layani, selesai, prioritas | 3j | Must |
| **S2-08** | Retry IHS terjadwal per klinik | 2j | Should |
| **S2-09** | Display ruang tunggu (kiosk) + suara panggilan | 4j | Should |
| **S2-10** | Suite isolasi butir 10: SATUSEHAT & antrian | 3j | Must |
| **S2-11** | Buffer & perbaikan | 3j | — |
| | **Total** | **41j** | |

Yang **tidak boleh** dipotong: S2-01, S2-02, S2-03, S2-10. Keempatnya fondasi yang dipakai ulang semua modul klinis berikutnya.

---

## 6. Rincian Task

### S2-00 — Spike: Akun & Kredensial Sandbox (1j) · *hari 1, pagi*

**Kerjakan**
- Ikuti panduan "Registrasi Akun & Institusi" dan "Akses Kode API Sandbox" di portal dokumentasi sandbox SATUSEHAT (`dokumentasisatusehat-stg.dto.kemkes.go.id`)
- Dari laptop, satu `curl` ke endpoint token sandbox dengan `client_credentials`, lalu satu `GET Patient?identifier=…` memakai NIK uji dari dokumentasi
- Catat di `docs/satusehat-sandbox.md` (tanpa kredensial): base URL, format respons token & umur token, contoh respons Patient, kode error yang ditemui

**Selesai kalau**
- Token terbit dan Patient lookup menjawab dari laptop → keputusan §2 terkonfirmasi

**Kalau gagal**
- **Kredensial belum terbit** (registrasi butuh verifikasi): sprint tetap jalan penuh dengan fake (S2-02). Lookup sungguhan pindah ke awal Sprint 3. Proses registrasi dimulai hari ini juga, karena waktunya tidak bisa dikendalikan.
- **Sandbox menolak karena whitelist IP:** baru di titik ini server dibutuhkan, dengan spek *staging* di §2. Pengembangan tetap di lokal dengan fake; server hanya untuk uji integrasi.

---

### S2-01 — Kredensial SATUSEHAT per Klinik + Token (4j)

**Kerjakan**

```
-- database PUSAT (FR-M0.1)
satusehat_credentials
  id  ·  tenant_id (FK, unik per environment)
  environment: staging | production      -- default staging (FR-M0.5)
  organization_id  ·  client_id
  client_secret (encrypted)
  verified_at  ·  last_error  ·  timestamps
```

- Halaman **Pengaturan → SATUSEHAT** di aplikasi klinik (permission `satusehat.view` / `satusehat.update`, hanya `clinic_admin`): isi kredensial, tombol **Uji koneksi**, tampilkan status terverifikasi
- `SatusehatTokenProvider`: tukar token, simpan sampai kedaluwarsa dikurangi margin (FR-M0.2)
- Secret tidak pernah dikirim balik ke frontend (tampilkan `••••` + 4 karakter terakhir client_id saja)
- Perubahan kredensial tercatat di jejak audit klinik (tanpa nilai secret, lihat `masked_attributes`)

**Selesai kalau**
- Uji koneksi menampilkan pesan spesifik: kredensial salah vs organisasi tidak cocok vs SATUSEHAT tidak terjangkau (AC M0: "bukan 'terjadi kesalahan'")
- Test: token klinik A tidak pernah dipakai untuk request klinik B

**Jebakan — ini persis risiko kritis PRD**
Kunci cache token **wajib** memuat id tenant *dan* environment secara eksplisit: `satusehat:token:<tenant_id>:<env>`. Pelajaran S1 (ARCHITECTURE §11): `CacheTenancyBootstrapper` hanya men-tag pemanggilan lewat `__call`, dan apa pun yang memakai `Cache::store()` atau dijalankan dari konteks pusat tidak ter-scope. Jangan bergantung pada tag. Tulis test isolasinya (S2-10) **sebelum** provider ini dipakai di mana pun.

**Keputusan yang perlu diambil di task ini**
PRD §8.3 meminta kredensial "terenkripsi dengan kunci terpisah dari database". `APP_KEY` sudah di environment, bukan di database, jadi encrypted cast biasa memenuhi bunyinya. Pertimbangkan kunci khusus (`SATUSEHAT_CREDENTIALS_KEY`) supaya rotasi `APP_KEY` tidak mematikan semua integrasi. Putuskan dan catat di ARCHITECTURE §19.

---

### S2-02 — Klien SATUSEHAT: Timeout, Retry, Arsip, Fake (4j)

**Kerjakan**
- `SatusehatClient` — satu-satunya jalan ke SATUSEHAT. Laravel HTTP client dengan:
  - timeout eksplisit (koneksi 3 detik, total 10 detik untuk job; **3 detik** untuk lookup interaktif)
  - retry eksponensial hanya untuk 5xx / timeout, **tidak** untuk 4xx
  - refresh token sekali saat 401, lalu menyerah
- Terjemahkan `OperationOutcome` FHIR menjadi pesan Bahasa Indonesia yang bisa ditindaklanjuti petugas
- Tabel tenant `satusehat_payload_archives`: arah, resource, method, status HTTP, request & response JSON, durasi, `request_id`. Retensi 90 hari (PRD §5.3) lewat perintah terjadwal. Tabel ini boleh di-DELETE oleh *pruning* saja, jadi daftarkan hak per tabelnya secara sadar.
- `FakeSatusehat` untuk test dan untuk `make dev` tanpa kredensial (env `SATUSEHAT_FAKE=true` di lokal), dengan beberapa NIK uji yang "ditemukan"

**Selesai kalau**
- Semua test berjalan tanpa jaringan
- SATUSEHAT yang lambat (simulasi 30 detik) tidak membuat request pendaftaran menunggu lebih dari ~3 detik

**Jebakan**
Arsip payload berisi data pasien. Ia hidup di database **tenant**, bukan pusat, dan ikut ekspor `tenant:delete`. Jangan tampilkan isinya di panel vendor atau Horizon. Job hanya membawa id, bukan payload (pola yang sama dengan token undangan di S1-08).

---

### S2-03 — Skema Pasien, Parser NIK, Nomor Rekam Medis (5j)

**Kerjakan**

```
patients  (extends ClinicalModel — tanpa DELETE di grant MySQL)
  id (uuid v7)  ·  medical_record_number (unik)
  nik (nullable, unik bila ada)  ·  identity_status: verified | ihs_pending | temporary
  ihs_number (nullable)  ·  ihs_checked_at  ·  ihs_attempts
  name  ·  birth_date  ·  sex  ·  mother_name
  address  ·  phone
  temporary_reason (nullable) -- bayi baru lahir, WNA, tidak sadar (FR-M1.4)
  timestamps

patient_consents
  patient_id  ·  text_version  ·  method: signature | initial | verbal_witnessed
  recorded_by  ·  recorded_at                      (FR-M1.8)
```

- `Nik` value object — validasi struktur (FR-M1.1):
  - 16 digit; kode provinsi dikenal
  - tanggal lahir tertanam valid (DD+40 untuk perempuan → jenis kelamin)
  - tanggal lahir tidak di masa depan
- Peringatan (bukan penolakan) kalau tanggal lahir/jenis kelamin di form tidak cocok dengan NIK
- `MedicalRecordNumberGenerator`: format per klinik dari `tenant_settings` (bawaan `RM-{YYYY}-{00000}`), **atomik** saat dua petugas menyimpan bersamaan (FR-M1.5)
- Daftarkan `patients` dan `patient_consents` di `database_grants` tanpa `DELETE`

**Selesai kalau**
- Test: `delete()` pada pasien melempar exception, `DELETE` mentah ditolak MySQL
- Test: dua pendaftaran paralel tidak pernah mendapat nomor RM yang sama
- Unit test parser NIK: laki-laki, perempuan (DD+40), tanggal tidak valid, kode provinsi tak dikenal

**Catatan untuk PRD**
FR-M1.1 menyebut "validasi checksum". **NIK tidak punya digit checksum.** Strukturnya: wilayah (6) + tanggal lahir (6) + nomor urut (4). Yang bisa divalidasi hanya strukturnya; keaslian NIK hanya bisa dikonfirmasi lewat lookup SATUSEHAT. Perbaiki kalimat itu di PRD di commit yang sama.

**Jebakan**
Validasi kode wilayah tingkat kecamatan butuh master wilayah Kemendagri (~7.000 kode). Sprint ini cukup **tingkat provinsi** (daftar pendek, statis di kode). Master wilayah lengkap masuk master data pusat bersama ICD-10 nanti, bukan di-*seed* ke tiap database klinik (PRD §5.1 poin 3).

---

### S2-04 — Form Pendaftaran + Lookup NIK + Duplikat + Consent (5j)

**Kerjakan**
- Halaman **Pendaftaran** (permission `patient.create`), bisa dioperasikan penuh dengan keyboard (PRD §8.5)
- Alur:
  1. Ketik NIK → cari di database klinik dulu (pasien lama → langsung ke langkah antrian)
  2. Tidak ada → lookup SATUSEHAT (FR-M1.2), batas 3 detik. **Temuan S2-00 di sandbox sungguhan:** yang didapat hanya nomor IHS dan nama **tersamar** (`Ar** Pu**`) — tidak ada data untuk mengisi form. Petugas mengetik nama; sistem mencocokkan awalan setiap kata dengan nama tersamar. Cocok → `verified` + `ihs_number`. Tidak cocok → tampilkan nama tersamar, pasien tetap `ihs_pending` (data SATUSEHAT bisa milik orang lain — terbukti di sandbox, lihat `docs/satusehat-sandbox.md`). Hasil `AMBIGUOUS` → `ihs_pending` dengan catatan untuk ditinjau
  3. Tidak ditemukan / SATUSEHAT mati → isi manual → `ihs_pending` (FR-M1.3). **Simpan tetap berhasil.**
  4. Pasien tanpa NIK → `temporary` dengan alasan wajib (FR-M1.4)
- Deteksi duplikat (FR-M1.6): NIK sama → tolak dengan tautan ke pasien yang ada; nama + tanggal lahir + nama ibu mirip → peringatan yang bisa dilewati dengan konfirmasi
- Consent (FR-M1.8): teks persetujuan berversi dari `tenant_settings`, wajib dicatat untuk pasien baru sebelum disimpan
- Setelah simpan: pilih poli → ambil nomor antrian (S2-06) di layar yang sama

**Selesai kalau**
- Pasien lama: NIK → nomor antrian < 20 detik (AC M1)
- Pasien baru dengan lookup sukses < 60 detik (AC M1)
- Test: SATUSEHAT timeout → pasien tetap tersimpan sebagai `ihs_pending`

**Jebakan**
Lookup dijalankan dari endpoint terpisah yang dipanggil frontend, **bukan** di dalam request simpan. Kalau digabung, SATUSEHAT yang lambat menahan tombol "Simpan". Respons lookup hanya boleh berisi data untuk mengisi form. Jangan menyimpan apa pun ke database sebelum petugas menekan simpan, karena itu memproses data pribadi tanpa consent.

---

### S2-05 — Pencarian & Detail Pasien, Audit Akses Baca (3j)

**Kerjakan**
- Daftar pasien: cari berdasarkan NIK, nomor RM, nama, tanggal lahir (permission `patient.view`). Paginasi, indeks yang tepat, target < 500 ms (PRD §8.1)
- Detail pasien: identitas, status IHS, consent, riwayat antrian
- Pasang `audit.access:patient` di rute detail (FR-M22.1). **Daftar** tidak dicatat per baris (keputusan #16)
- Amandemen identitas lewat `amend()` dengan alasan (FR-M22.4)

**Selesai kalau**
- Test: membuka detail pasien menulis satu baris audit akses; membuka ulang dalam 60 detik tidak menulis lagi
- Test: `registrar` tidak melihat menu yang bukan haknya; akses langsung → 403

---

### S2-06 — Antrian: Skema, Penomoran Atomik, Status (4j)

**Kerjakan**

```
queue_entries  (tanpa DELETE — riwayat kunjungan)
  id  ·  queue_date  ·  polyclinic_id  ·  number  ·  display_code ("A-007")
  patient_id  ·  priority: none | elderly | pregnant | disability | emergency
  status: waiting | called | serving | done | cancelled | no_show
  called_at  ·  serving_at  ·  finished_at  ·  handled_by
  unique (queue_date, polyclinic_id, number)
```

- Nomor per poli per hari, reset harian (FR-M2.1), prefix dari `polyclinics.queue_prefix` (FR-M2.2, sudah ada sejak S1)
- Penomoran atomik: baris penghitung per (poli, tanggal) dengan `lockForUpdate`, bukan `MAX(number)+1`
- Transisi status sebagai aturan di enum (pola `TenantStatus`), bukan tersebar di controller (FR-M2.5)
- **Zona waktu:** "hari ini" mengikuti zona waktu klinik (`Asia/Makassar` sebagai bawaan, bisa per klinik), bukan UTC server

**Selesai kalau**
- Test: 20 pengambilan nomor paralel → 20 nomor unik berurutan
- Test: pukul 00.30 WITA nomor kembali ke 001
- Test: transisi yang tidak sah (mis. `done` → `waiting`) ditolak

---

### S2-07 — Layar Petugas Antrian (3j)

**Kerjakan**
- Halaman **Antrian** per poli: daftar menunggu, tombol panggil berikutnya / panggil ulang / layani / selesai / tidak hadir / batal (permission `queue.update`)
- Prioritas (FR-M2.7): pasien berprioritas naik ke atas daftar panggil, dengan alasan prioritas yang tampil. Mengubah prioritas tercatat di jejak audit
- Pembaruan daftar lewat polling Inertia (pola `usePoll` dari S1-10), bukan websocket

**Selesai kalau**
- Dua petugas di poli yang sama tidak bisa memanggil pasien yang sama (test konkurensi)

**Keputusan (6 Des 2026, setelah S2-06)**
- **Urutan panggil: prioritas mutlak.** Gawat darurat → lansia / ibu hamil /
  disabilitas (setara) → tanpa prioritas; di tingkat yang sama urut nomor
  (`QueuePriority::rank()`). Selang-seling (mis. 1 prioritas tiap 2 reguler)
  ditunda sampai klinik pilot memintanya, lalu dijadikan pengaturan per klinik.
- **Saran "Lansia" untuk usia ≥ 60** (batas UU 13/1998) menjadi pengaturan per
  klinik `queue.suggest_elderly_priority`, bawaan menyala. Klinik yang
  mayoritas pasiennya lansia bisa mematikannya supaya prioritas tetap bermakna.
- SATUSEHAT tidak mengatur antrian; tidak ada aturan prioritas lansia yang
  dikirim. Pemetaan ke `Encounter` diperiksa ulang di Sprint 3.

**Catatan implementasi**
- "Panggil berikutnya" mengunci baris poli sebagai mutex, bukan `SKIP LOCKED`
  (ARCHITECTURE keputusan #38). Diuji: 5 proses × 4 panggilan → 20 pasien
  berbeda; pemanggil yang bertemu pembatalan yang belum commit melewati pasien
  itu, bukan gagal.
- Endpoint transisi tidak menerima `called`: memanggil hanya lewat urutan.
- Polling mengirim `X-Passive-Refresh` supaya tidak memperpanjang sesi idle.

---

### S2-08 — Retry IHS Terjadwal (2j) · *Should*

**Kerjakan**
- Scheduler → satu job per klinik aktif (`TenantAwareJob`) → lookup ulang pasien `ihs_pending` dengan backoff (1 jam, 6 jam, 24 jam, lalu harian, berhenti setelah 14 hari dan tampilkan di daftar "perlu tindakan")
- Batasi jumlah lookup per klinik per jalan, supaya satu klinik dengan 500 pasien tertunda tidak menghabiskan kuota bersama

**Selesai kalau**
- Test: job klinik A hanya memproses pasien A, memakai kredensial A, walaupun worker terakhir berjalan di konteks B

**Catatan implementasi**
- Jadwal tanpa kolom baru: dari `ihs_attempts` + `ihs_checked_at`; 14 hari =
  percobaan ke-16 (ARCHITECTURE keputusan #40).
- Gangguan tingkat klinik (SATUSEHAT mati, kredensial ditolak) menghentikan
  jalan tanpa menghabiskan jatah percobaan pasien.
- Batas per jalan: 25 pasien dan 20 detik. "Perlu tindakan" = filter status di
  daftar pasien.
- Ditambahkan atas persetujuan (6 Des): tombol "Cari ulang di SATUSEHAT" di
  detail pasien, dan amandemen nama mengembalikan pasien `name_mismatch` ke
  jadwal pencarian ulang.

---

### S2-09 — Display Ruang Tunggu + Suara (4j) · *Should*

**Kerjakan**
- Halaman display mode kiosk (FR-M2.3) yang dibuka TV/komputer murah lewat browser tanpa login staf: diakses lewat **token display** yang dibuat dan dicabut `clinic_admin` (disimpan hash-nya)
- Tampilkan nomor & poli yang sedang dipanggil, serta beberapa nomor berikutnya. **Tanpa nama pasien** — layar ruang tunggu dilihat semua orang (UU PDP)
- Polling 2 detik (AC: lag < 3 detik)
- Suara panggilan (FR-M2.4) dengan Web Speech API `id-ID`: "Nomor antrian A tujuh, silakan ke Poli Umum". Bunyi *chime* sebagai cadangan kalau suara `id-ID` tidak tersedia di browser TV

**Selesai kalau**
- Test: token display klinik A tidak bisa membaca antrian klinik B; token yang dicabut langsung ditolak
- Uji manual di satu browser TV/Android murah kalau tersedia

**Jebakan**
Ketersediaan suara `id-ID` berbeda-beda per perangkat dan browser. Browser juga sering memblokir audio sebelum ada interaksi pengguna, jadi display butuh satu klik "Aktifkan suara" saat pertama dibuka. Uji di perangkat sungguhan sebelum menjanjikan fitur ini ke klinik.


**Catatan implementasi**
- Token 48 karakter, disimpan hash SHA-256, tampil sekali; dicabut =
  `revoked_at` (ARCHITECTURE keputusan #41). Menu: Pengaturan → Display.
- Layar hanya kode nomor + poli; jenis prioritas juga tidak ditampilkan
  (ibu hamil/disabilitas = informasi kesehatan).
- Pengumuman: chime lalu suara `id-ID` bila ada; panggil ulang diumumkan lagi.
- Belum diuji di TV/Android sungguhan.
---

### S2-10 — Suite Isolasi Butir 10: SATUSEHAT & Antrian (3j)

Tambahkan ke `tests/Feature/TenantIsolationTest.php`:

1. Token SATUSEHAT klinik A dan B tersimpan di kunci berbeda, dan request A tidak pernah membawa token B (fake mencatat header `Authorization` per request)
2. **Risiko kritis PRD:** job lookup klinik A dan B diselang-seling di **worker Redis sungguhan** yang terakhir berada di konteks klinik lain. Setiap request keluar membawa kredensial dan `organization_id` pemiliknya
3. Arsip payload klinik A tidak terlihat dari B maupun pusat
4. Nomor antrian A-001 di klinik A dan B independen; pasien dengan NIK sama boleh ada di dua klinik
5. Token display A ditolak di subdomain B
6. Kredensial SATUSEHAT tidak pernah muncul di props Inertia, payload job, atau Horizon

Aturan S1 tetap: tulis test-nya, pastikan gagal, baru perbaiki. Lakukan uji mutasi pada kunci cache token (buang id tenant dari kunci → test 1 dan 2 wajib merah).

**Catatan implementasi (7 Des 2026)**
- Uji mutasi wajib awalnya **hanya** memerahkan test bentuk kunci; test worker
  tetap hijau karena kedua klinik memakai Client ID berbeda. Ditambah test
  perilaku: Client ID sama, secret klinik B dicabut → job B harus gagal, bukan
  menumpang token A. Kini keduanya merah di bawah mutasi.
- Test sapuan butir 6 menemukan celah sungguhan: **Client ID tercatat utuh di
  Log Audit** (append-only, dibaca admin klinik). Kini dicatat tersamar seperti
  layar pengaturan. Baris audit lama di database dev masih memuat Client ID
  utuh — belum ada klinik sungguhan.
- Fixture job lookup kini juga membaca `Organization/{id}`, supaya
  `organization_id` per request ikut terbukti (bentuk Encounter Sprint 3).

---

## 7. Jadwal Harian

### Minggu 1 — Pipa SATUSEHAT & Pasien

| Hari | Fokus | Target akhir hari |
|---|---|---|
| **1** | S2-00 + mulai S2-01 | Registrasi sandbox berjalan/selesai; tabel kredensial ada |
| **2** | S2-01 + S2-10 (butir 1) | Token per klinik terbukti terisolasi |
| **3** | S2-02 | Klien + fake + arsip; lookup lambat tidak memblokir |
| **4** | S2-03 | Skema pasien, parser NIK, nomor RM atomik |
| **5** | S2-04 | Pasien bisa didaftarkan, online maupun offline |

**Checkpoint akhir Minggu 1 — jawab jujur:**
> Bisakah aku mendaftarkan pasien dengan NIK dan melihat datanya terisi dari SATUSEHAT (atau fake), lalu mendaftarkan pasien lain saat SATUSEHAT dimatikan?

Kalau **belum**, potong S2-09 dan S2-08, lalu gunakan hari 6 untuk menuntaskannya. Antrian tanpa pasien yang benar tidak ada artinya.

### Minggu 2 — Antrian & Pembuktian

| Hari | Fokus | Target akhir hari |
|---|---|---|
| **6** | S2-05 + S2-06 | Cari & buka pasien (teraudit); nomor antrian atomik |
| **7** | S2-07 | Petugas memanggil dan menyelesaikan antrian |
| **8** | S2-10 (sisa) + S2-08 | Suite isolasi butir 10 hijau; retry IHS jalan |
| **9** | S2-09 | Display ruang tunggu bersuara |
| **10** | S2-11 + demo + retro | Skrip demo lolos; ARCHITECTURE diperbarui |

---

## 8. Skrip Demo Akhir Sprint

1. Login sebagai admin Klinik Melati → **Pengaturan → SATUSEHAT** → isi kredensial sandbox → **Uji koneksi** hijau
2. Isi kredensial salah di Klinik Anggrek → pesan error spesifik, bukan "terjadi kesalahan"
3. Login sebagai registrar Melati → ketik NIK uji → data terisi dari SATUSEHAT → catat consent → simpan → pilih Poli Umum → dapat **A-001**
4. Matikan jaringan (atau `SATUSEHAT_FAKE_DOWN=true`) → daftarkan pasien baru → **tetap tersimpan**, berstatus "IHS tertunda"
5. Ketik NIK pasien dari langkah 3 → sistem mengenali pasien lama → nomor **A-002** dalam < 20 detik
6. Buka TV/tab kedua dengan tautan display → login sebagai dokter → **Panggil berikutnya** → display menampilkan A-001 dan bersuara, tanpa nama pasien
7. Buka detail pasien → tunjukkan baris "akses rekam medis" di log audit
8. Coba `delete()` pasien lewat tinker → **ditolak di level database**
9. Nyalakan jaringan, jalankan retry IHS → pasien langkah 4 berubah menjadi terverifikasi
10. `php artisan test` hijau, termasuk butir 10 suite isolasi

---

## 9. Risiko Sprint

| Risiko | Tanda awal | Rencana |
|---|---|---|
| Kredensial sandbox lama terbit | Hari 2 belum ada balasan | Kerjakan semuanya dengan fake; lookup sungguhan jadi task pertama Sprint 3. Jangan menunggu |
| Sandbox mewajibkan whitelist IP | `curl` dari laptop ditolak padahal kredensial benar | Baru beli VPS staging (spek §2) khusus untuk uji integrasi. Pengembangan tetap lokal |
| Format respons sandbox berbeda dari dokumentasi | Fake dan sandbox memberi hasil berbeda | Fake dibangun dari respons **sungguhan** yang direkam di S2-00, bukan dari dokumentasi |
| Lookup lambat memblokir pendaftaran | Tombol simpan menunggu | Lookup di endpoint terpisah dengan timeout 3 detik (S2-04) |
| Penomoran antrian/RM bentrok | Duplikat di uji konkurensi | Baris penghitung + `lockForUpdate`, diuji paralel |
| Suara `id-ID` tidak ada di TV klinik | Display bisu di perangkat uji | Chime cadangan; fitur suara dijanjikan setelah diuji di perangkat klinik |
| Tergoda mulai Encounter | "Sekalian saja" | Encounter butuh IHS ID dokter dan lokasi — Sprint 3. Lihat §1 |

---

## 10. Setelah Sprint 3: Paket "Pra-Pilot" (Sebelum Data Pasien Sungguhan)

Bukan bagian sprint ini, tetapi dicatat supaya tidak terlupa. Semua butir ini **wajib** selesai sebelum klinik design partner memasukkan satu pun pasien sungguhan:

| Butir | Sumber |
|---|---|
| Server produksi di Indonesia + deploy (S1-11, spek produksi §2) | PRD §8.4, Sprint 1 |
| 2FA `clinic_admin` dan operator vendor | FR-M21.5, ARCHITECTURE §20 |
| Backup harian terenkripsi di lokasi terpisah + uji restore | FR-M22.6, FR-M22.7 |
| Enkripsi arsip ekspor tenant | ARCHITECTURE §20 |
| Jejak vendor append-only di level MySQL | ARCHITECTURE §20 |
| Pendaftaran PSE dimulai | PRD §8.4 — bisa makan berminggu-minggu, mulai paralel sejak sekarang |
| Perjanjian pemrosesan data (klinik = Pengendali, vendor = Prosesor) | PRD §8.4 |

---

## 11. Penyesuaian Kapasitas

| Kapasitas | Penyesuaian |
|---|---|
| **~20 jam** | Jadikan 3 minggu, atau potong S2-09 dan S2-08. Display bisa sementara diganti layar petugas yang diputar ke ruang tunggu |
| **~40 jam** | Rencana ini apa adanya |
| **~70 jam** | Selesai hari ke-7; sisa waktu: penonaktifan akun + pencabutan sesi (FR-M21.7), atau mulai skema Encounter |

**Aturan pemotongan, terurut:** S2-09 → S2-08 → prioritas di S2-07 → *berhenti di sini*.

---

## 12. Retro — Tiga Pertanyaan

1. Berapa lama sebenarnya kredensial sandbox terbit, dan apakah fake yang kubangun cocok dengan respons sungguhan?
2. Adakah momen kredensial atau token SATUSEHAT hampir terbawa ke klinik lain? Sudahkah ada test-nya?
3. Apa yang harus beres sekarang supaya Encounter di Sprint 3 tidak tersendat? (IHS ID dokter dan lokasi?)
