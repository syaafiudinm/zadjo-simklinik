# Arsitektur Sistem — SIMKlinik

> Dokumen ini menggambarkan arsitektur **sebagaimana sudah dibangun** sampai
> Sprint 2 task S2-03. Bagian yang masih rencana ditandai **⏳ Belum dibangun**
> dan merujuk ke [PRD](../PRD-SIM-Klinik-SaaS.md),
> [Sprint 1](../Sprint-1-Fondasi.md), atau
> [Sprint 2](../Sprint-2-Pendaftaran-Antrian.md).
>
> Kalau dokumen ini dan kode berbeda, kode yang benar. Perbarui dokumen ini di
> PR yang sama dengan perubahan arsitekturnya.

## Daftar isi

1. [Ringkasan](#1-ringkasan)
2. [Konteks sistem](#2-konteks-sistem)
3. [Stack teknologi](#3-stack-teknologi)
4. [Model multi-tenant](#4-model-multi-tenant)
5. [Domain & routing](#5-domain--routing)
6. [Siklus hidup request](#6-siklus-hidup-request)
7. [Lapisan data](#7-lapisan-data)
8. [Siklus hidup tenant](#8-siklus-hidup-tenant)
9. [Autentikasi](#9-autentikasi)
10. [Otorisasi (RBAC)](#10-otorisasi-rbac)
11. [State proses & isolasi](#11-state-proses--isolasi)
12. [Audit trail](#12-audit-trail)
13. [Antrian & worker](#13-antrian--worker)
14. [Lapisan keamanan](#14-lapisan-keamanan)
15. [Frontend](#15-frontend)
16. [Strategi testing](#16-strategi-testing)
17. [Lingkungan pengembangan](#17-lingkungan-pengembangan)
18. [Peta kode](#18-peta-kode)
19. [Catatan keputusan](#19-catatan-keputusan)
20. [Belum dibangun & utang yang diketahui](#20-belum-dibangun--utang-yang-diketahui)

---

## 1. Ringkasan

SIMKlinik adalah SaaS rekam medis elektronik untuk klinik di Indonesia. Setiap
klinik (**tenant**) punya:

- **subdomain** sendiri: `klinik-melati.simklinik.id`
- **database MySQL** sendiri: `simklinik_klinik_melati`
- **user MySQL** sendiri, yang hanya punya grant ke database itu

Satu codebase Laravel dan satu deployment melayani semua klinik. Database
**pusat** hanya menyimpan registry tenant dan tidak pernah berisi data klinis.

Prinsip yang menentukan hampir semua keputusan di bawah: **isolasi antar klinik
harus struktural, bukan disiplin.** Tidak ada `where tenant_id = ?` yang bisa
terlupa, karena data klinik lain secara fisik berada di database yang tidak bisa
dijangkau koneksi aktif.

---

## 2. Konteks sistem

```mermaid
flowchart LR
    subgraph Pengguna
        staf["Staf klinik<br/>(admin, pendaftaran, dokter, …)"]
        vendor["Operator vendor"]
    end

    subgraph SIMKlinik
        app["Aplikasi Laravel + Inertia/React"]
        worker["Worker antrian"]
        central[("DB pusat<br/>simklinik_central")]
        tenants[("DB per klinik<br/>simklinik_&lt;slug&gt;")]
        redis[("Redis<br/>cache · sesi · antrian")]
    end

    mail["SMTP<br/>(lokal: Mailpit)"]
    satusehat["SATUSEHAT<br/>FHIR R4 · OAuth2"]

    staf -- "HTTPS · &lt;slug&gt;.simklinik.id" --> app
    vendor -- "HTTPS · admin.simklinik.id<br/>(panel vendor, Horizon)" --> app
    app --> central
    app --> tenants
    app --> redis
    worker --> redis
    worker --> central
    worker --> tenants
    worker --> mail
    app --> mail
    app -- "lookup NIK (interaktif)" --> satusehat
    worker -- "retry IHS tiap jam (S2-08)" --> satusehat
    worker -. "⏳ Encounter (S3)" .-> satusehat
```

---

## 3. Stack teknologi

| Lapisan | Pilihan | Catatan |
|---|---|---|
| Bahasa & framework | PHP 8.3+, Laravel 12 | |
| Multi-tenancy | `stancl/tenancy` v3 | Mode multi-database, identifikasi subdomain |
| Frontend | Inertia.js 2 + React 19 + TypeScript | Tanpa lapisan API terpisah |
| Styling | Tailwind CSS v4 | Komponen dasar gaya shadcn di `resources/js/Components/ui` |
| Build | Vite 7 | |
| Database | MySQL 8.4 | Bukan MariaDB — perilaku JSON/CTE/indeks berbeda |
| Cache, sesi, antrian | Redis 7 | Client `predis` di dev, `phpredis` direkomendasikan di produksi |
| Otorisasi | `spatie/laravel-permission` v8 | Tabelnya di database tenant |
| Antrian | Laravel Horizon 5 | Dashboard di `admin.<domain>/horizon`, login vendor |
| Email lokal | Mailpit | |
| Testing | Pest 4 | Melawan MySQL & Redis sungguhan |

---

## 4. Model multi-tenant

### 4.1 Tiga lapis isolasi

```mermaid
flowchart TB
    L1["<b>Lapis 1 — Routing</b><br/>Rute tenant hanya cocok di pola domain {tenant}.&lt;domain&gt;.<br/>Rute pusat dijaga PreventAccessFromTenantDomains."]
    L2["<b>Lapis 2 — Koneksi aplikasi</b><br/>DatabaseTenancyBootstrapper mengganti koneksi default<br/>ke database tenant yang teridentifikasi."]
    L3["<b>Lapis 3 — Grant MySQL</b><br/>Koneksi tenant login sebagai user MySQL khusus<br/>dengan hak DML per tabel di databasenya sendiri, tanpa DDL.<br/>Koneksi pusat login sebagai user yang hanya berhak atas database pusat."]
    L1 --> L2 --> L3
```

Lapis 3 tetap menahan meskipun lapis 1 dan 2 salah konfigurasi: user MySQL
klinik A **ditolak oleh MySQL** saat membaca database klinik B. Hal ini diuji di
`TenantProvisioningTest`. Lapis yang sama membuat `audit_logs` append-only dan
data klinis tidak bisa di-hard-delete, bahkan lewat query mentah (§7.3), serta
membuat koneksi pusat tidak bisa menjangkau tabel klinis (§7.3).

### 4.2 Yang dibuat tenant-aware

| Bootstrapper / mekanisme | Efek |
|---|---|
| `DatabaseTenancyBootstrapper` | Koneksi default → `tenant` (database & user MySQL klinik) |
| `CacheTenancyBootstrapper` | `cache()->get/put` diberi tag `tenant<id>` |
| `FilesystemTenancyBootstrapper` | `storage_path()` & disk `local`/`public` di-suffix per tenant |
| `QueueTenancyBootstrapper` | Job yang di-dispatch dari konteks tenant membawa `tenant_id`; worker menginisialisasi tenancy sebelum job di-unserialize (§13) |
| Listener di `TenancyServiceProvider` | Reset singleton yang membawa state tenant (§11) |

> **Perhatian:** `CacheTenancyBootstrapper` **hanya** men-tag panggilan yang
> lewat `__call` pada cache manager. Kode yang memanggil `store()` atau
> `driver()` langsung — misalnya `RateLimiter` dan spatie permission — **tidak**
> ter-scope otomatis. Lihat §11.

---

## 5. Domain & routing

### 5.1 Pemetaan host

| Host | Konteks | Dilayani oleh |
|---|---|---|
| `simklinik.localhost` / `simklinik.id` | Pusat | `routes/central.php` |
| `admin.simklinik.*` | Pusat (subdomain dipesan) | Panel vendor `routes/vendor.php`, dashboard Horizon `/horizon` |
| `<slug>.simklinik.*` | Tenant | `routes/tenant.php` |
| Host lain | — | 404 "Klinik tidak ditemukan" |

Domain dibaca dari env `CENTRAL_DOMAIN` dan `CENTRAL_DOMAINS`. Subdomain yang
dipesan (`admin`, `www`, `api`, `horizon`, dll.) ada di
`config/tenancy.php → reserved_subdomains`. Host panel vendor dan Horizon dibaca
dari `VENDOR_DOMAIN` (bawaan `admin.<CENTRAL_DOMAIN>`) oleh **kedua** berkas
konfigurasi (`simklinik.vendor.domain`, `horizon.domain`), supaya keduanya tidak
pernah berpisah host.

Di lokal dipakai `.localhost`, karena Chrome, Safari, dan Firefox meresolvenya ke
127.0.0.1 tanpa dnsmasq atau `/etc/hosts`.

### 5.2 Pemisahan di level pencocokan rute

```php
// routes/tenant.php
Route::domain('{tenant}.'.$centralDomain)
    ->where(['tenant' => "(?!(?:admin|www|…)\\.)".TenantSlug::PATTERN])
```

- Urutan pendaftaran (`bootstrap/app.php`): **tenant → vendor → pusat**. Rute
  tenant dibatasi pola domain; kalau urutannya dibalik, `/` di subdomain klinik
  akan dilayani landing page pusat tanpa satu pun error. Rute vendor dibatasi
  ke satu host (`admin.<domain>`) dan harus mendahului rute pusat supaya `/` di
  host admin menjadi panel, bukan landing page.
- Rute **pusat** tidak dibatasi domain (supaya nama rutenya unik dan bisa
  di-cache), tetapi dijaga `PreventAccessFromTenantDomains`.
- Parameter `{tenant}` dibuang dari rute oleh `EnsureTenantIsUsable`, dan diisi
  otomatis untuk `route()` lewat `URL::defaults()` saat tenancy aktif.
- Pola slug (`TenantSlug::PATTERN`) dipakai bersama oleh validasi dan constraint
  rute. Hasilnya, tidak mungkin ada slug yang lolos validasi tetapi tidak cocok
  dengan rute.

### 5.3 Rute yang tersedia

| Metode | Path (di subdomain tenant) | Nama | Proteksi |
|---|---|---|---|
| GET/POST | `/login` | `login`, `login.store` | guest, throttle per tenant |
| GET/POST | `/forgot-password` | `password.request`, `password.email` | guest, `throttle:tenant-password-email` |
| GET/POST | `/reset-password/{token}`, `/reset-password` | `password.reset`, `password.store` | guest |
| GET/POST | `/invitation/{token}`, `/invitation` | `invitation.accept`, `invitation.store` | guest |
| GET | `/` | `tenant.dashboard` | auth, idle |
| GET | `/session/heartbeat` | `session.heartbeat` | auth, idle |
| POST | `/logout` | `logout` | auth, idle |
| GET | `/users` | `users.index` | auth, idle, `permission:user.view` + policy |
| GET/POST | `/users/create`, `/users` | `users.create`, `users.store` | auth, idle, `permission:user.create` + policy |
| GET | `/audit-logs` | `audit-logs.index` | auth, idle, `permission:audit_log.view` |

Rute pusat: `GET /` (`central.home`, landing publik tanpa daftar klinik) dan
`GET /up` (health check).

Rute panel vendor, hanya di `admin.<domain>` (`routes/vendor.php`). Semua rute
melewati `ScopeSessionToCentral` (§9.3):

| Metode | Path | Nama | Proteksi |
|---|---|---|---|
| GET/POST | `/login` | `vendor.login`, `vendor.login.store` | `guest:vendor`, throttle per (email, IP) |
| GET | `/` | `vendor.home` → `/tenants` | `auth:vendor`, idle |
| GET | `/session/heartbeat` | `vendor.session.heartbeat` | `auth:vendor`, idle |
| POST | `/logout` | `vendor.logout` | `auth:vendor`, idle |
| GET | `/tenants` | `vendor.tenants.index` | `auth:vendor`, idle |
| GET/POST | `/tenants/create`, `/tenants` | `vendor.tenants.create`, `vendor.tenants.store` | `auth:vendor`, idle |
| GET | `/tenants/{slug}` | `vendor.tenants.show` | `auth:vendor`, idle |
| PUT | `/tenants/{slug}/status` | `vendor.tenants.status` | `auth:vendor`, idle |
| GET | `/horizon/*` | (Horizon) | `ScopeSessionToCentral`, `auth:vendor` + gate Horizon |

Middleware tambahan yang bisa dipasang di rute: `audit.access:<parameter>` untuk
mencatat akses baca rekam medis (§12.3).

---

## 6. Siklus hidup request

### 6.1 Urutan middleware rute tenant

```mermaid
flowchart TD
    A([Request ke klinik-melati.simklinik.id]) --> B[InitializeTenancyBySubdomain]
    B -->|slug tidak dikenal| X1[/404 Errors/TenantNotFound/]
    B --> C["Cookie & StartSession<br/>(grup web)"]
    C --> D[HandleInertiaRequests<br/>daftarkan props bersama]
    D --> E[ScopeSessionToTenant]
    E -->|sesi milik tenant lain| E2[Bakar sesi, lanjut sebagai tamu]
    E2 --> F
    E --> F[EnsureTenantIsUsable]
    F -->|provisioning| X2[/503 Errors/TenantProvisioning/]
    F -->|suspended| X3[/403 Errors/TenantSuspended/]
    F -->|read_only + tulis<br/>di luar allowlist| X4[/403 Errors/Forbidden/]
    F --> G[Authenticate]
    G -->|tamu| X5[/302 → /login/]
    G --> H[EnforceIdleTimeout]
    H -->|idle > batas klinik| X6[/302 → /login + pesan/]
    H --> I[permission:… middleware]
    I -->|tanpa permission| X7[/403 Errors/Forbidden/]
    I --> J[Controller → Gate/Policy → Inertia::render]
```

Sebelum semua itu, `AssignRequestId` (grup `web`) memberi request id korelasi
yang dicatat di setiap baris audit, dikembalikan di header `X-Request-Id`, dan
ikut terbawa ke job antrian lewat Context Laravel.

**Urutan ini dipaksakan secara eksplisit** di
`TenancyServiceProvider::makeTenancyMiddlewareHighestPriority()`. Laravel
mengurutkan ulang middleware yang ada di daftar prioritasnya, dan `Authenticate`
termasuk di daftar itu. Tanpa penetapan eksplisit, `auth` akan berjalan sebelum
gerbang status tenant, sehingga klinik yang ditangguhkan mengarahkan tamu ke
halaman login alih-alih menjelaskan bahwa aksesnya dihentikan.

### 6.2 Aturan status tenant

| Status | Baca | Tulis | Login |
|---|---|---|---|
| `provisioning` | ✗ (503) | ✗ | ✗ |
| `active` | ✓ | ✓ | ✓ |
| `read_only` | ✓ | ✗ (403) kecuali allowlist | ✓ |
| `suspended` | ✗ (403) | ✗ | ✗ |

Allowlist tulis di mode `read_only`: `login.store`, `logout`, `password.email`,
`password.store`, `invitation.store`. Semuanya jalur untuk *masuk* ke sistem.
Memblokir login sama saja memblokir akses baca rekam medis, yang dilarang
**FR-M23.4**.

Aturan ini hidup di `App\Enums\TenantStatus` (`allowsAccess()`,
`allowsWrites()`), bukan tersebar di middleware.

### 6.3 Penanganan error

Diatur di `bootstrap/app.php → withExceptions`:

- **403** selalu dirender sebagai `Errors/Forbidden`. Bila pengguna sudah login di
  dalam klinik, kejadian `access_denied` dicatat ke jejak audit. Pesan dari Laravel/spatie
  diganti pesan generik berbahasa Indonesia; hanya pesan dari `abort(403, '…')`
  yang diteruskan (`App\Support\ForbiddenMessage`).
- **419** (CSRF kedaluwarsa) diarahkan kembali ke halaman sebelumnya dengan
  pesan flash.

---

## 7. Lapisan data

### 7.1 Database pusat — `simklinik_central`

```mermaid
erDiagram
    tenants ||--o{ domains : "punya"
    tenants ||--o{ tenant_settings : "punya"

    tenants {
        uuid id PK "UUID v7"
        string slug UK "= subdomain, max 40"
        string name
        string status "provisioning|active|read_only|suspended"
        string plan
        string db_connection "null = template default"
        string db_host "diisi sejak dibuat"
        smallint db_port "diisi sejak dibuat"
        string db_name "simklinik_<slug>"
        string db_username "sk_<slug>_<acak>"
        text db_password "encrypted cast"
        timestamp activated_at
        json data "kolom luapan (VirtualColumn)"
    }
    domains {
        bigint id PK
        string domain UK "fragmen subdomain"
        uuid tenant_id FK
    }
    tenant_settings {
        bigint id PK
        uuid tenant_id FK
        string key "unik per tenant"
        json value
    }
```

Tabel panel vendor (S1-10):

| Tabel | Isi |
|---|---|
| `vendor_users` | Akun operator vendor: nama, email unik, password, `last_login_at`. Tanpa `remember_token` |
| `vendor_activity_logs` | Jejak tindakan operator: login/gagal/kunci/keluar, klinik didaftarkan, status diubah (dari, ke, alasan). Tanpa foreign key, dengan label pelaku dan klinik, supaya jejak bertahan setelah operator atau kliniknya dihapus |

Tabel integrasi (S2-01):

| Tabel | Isi |
|---|---|
| `satusehat_credentials` | Kredensial SATUSEHAT per klinik per environment (unik `tenant_id` + `environment`): Organization ID, Client ID, Client Secret **terenkripsi**, hasil uji koneksi terakhir. FK ke `tenants`, ikut terhapus bersama klinik. Selalu dibaca lewat `tenant()->satusehatCredential()` (§13.5) |

Tabel lain di pusat: `cache`, `cache_locks`, `jobs`, `job_batches`,
`failed_jobs` (bawaan Laravel).

**Tentang kolom `db_*`.** `Tenant::internalPrefix()` dikosongkan, sehingga
`stancl/tenancy` membaca semua kolom berawalan `db_` langsung sebagai konfigurasi
koneksi PDO (`db_host` → `host`). Dua konsekuensinya:

- **Jangan** menambah kolom berawalan `db_` untuk keperluan lain.
- Kolom `db_*` bernilai null diabaikan (`TenantDatabaseConfig`), bukan menimpa
  nilai koneksi template dengan null.

**Kolom luapan `data`** menyimpan atribut sementara selama provisioning:
`admin_email`, `admin_name`, `provisioning_step`, `provisioning_owns_database`.

### 7.2 Database tenant — `simklinik_<slug>`

```mermaid
erDiagram
    users ||--o{ model_has_roles : ""
    roles ||--o{ model_has_roles : ""
    roles ||--o{ role_has_permissions : ""
    permissions ||--o{ role_has_permissions : ""
    users ||--o{ model_has_permissions : ""
    permissions ||--o{ model_has_permissions : ""

    users {
        bigint id PK
        string name
        string email UK "unik per klinik, bukan global"
        string password
        timestamp last_login_at
        timestamp activated_at "null = undangan belum diterima"
    }
    roles { bigint id PK
        string name
        string guard_name }
    permissions { bigint id PK
        string name "modul.aksi"
        string guard_name }
    polyclinics {
        bigint id PK
        string code UK
        string name
        string queue_prefix UK
        bool is_active
    }
    audit_logs {
        bigint id PK
        timestamp occurred_at "mikrodetik"
        string event
        bigint actor_id "tanpa FK"
        string actor_label "salinan saat kejadian"
        string auditable_type
        string auditable_id
        string auditable_label
        json old_values
        json new_values
        text reason "wajib untuk amandemen"
        string channel "http|queue|console"
        uuid request_id
        string ip_address
        json context
    }
```

Tabel lain: `password_reset_tokens`, `user_invitation_tokens`, `sessions`,
`migrations`.

Tabel Sprint 2:

| Tabel | Isi | Catatan |
|---|---|---|
| `patients` | Identitas pasien (M1): nomor RM, NIK (unik bila ada), status identitas (`verified` / `ihs_pending` / `temporary`), nomor IHS, nama, tanggal lahir, jenis kelamin, nama ibu, alamat, telepon | `ClinicalModel`, PK UUID v7. Invarian identitas dijaga di model (§7.5) |
| `patient_consents` | Persetujuan pemrosesan data (FR-M1.8): versi teks, metode, petugas, waktu | Append-only; perubahan = baris baru |
| `sequences` | Penghitung bernama (`mrn:2026`, nanti antrian per poli per hari) | Atomik, tidak pernah dihapus (§7.5) |
| `satusehat_payload_archives` | Setiap panggilan SATUSEHAT: metode, path + query tersamar, status, durasi, percobaan, badan respons bila boleh | Retensi 90 hari (§13.5). Tanpa header |

Migrasi tenant ada di `database/migrations/tenant/` dan dijalankan dengan
`php artisan tenants:migrate`. Migrasi pusat (`database/migrations/`) tidak
pernah menyentuhnya, karena Laravel tidak memindai subfolder.

### 7.3 Hak akses MySQL per tabel

MySQL **tidak bisa** mencabut hak di level tabel yang diberikan di level
database. Selama user runtime memegang `DELETE ON db.*`, perintah
`REVOKE DELETE ON db.audit_logs` ditolak. Karena itu aplikasi memakai empat
koneksi dengan kredensial berbeda:

| Koneksi | Kredensial | Hak | Dipakai untuk |
|---|---|---|---|
| `mysql` (pusat) | `DB_USERNAME` (`simklinik`) | Penuh, **hanya** atas database pusat | Registry tenant, landing, panel vendor, antrian gagal |
| `tenant` | user MySQL tenant (`sk_…`) | DML **per tabel**, tanpa DDL | Semua kode di dalam klinik, seeder, worker |
| `tenancy_admin` | `TENANCY_ADMIN_DB_*` (root) | Admin server | `CREATE DATABASE/USER`, `GRANT`, `DROP`; template koneksi tenant |
| `tenant_migrator` | sama dengan `tenancy_admin`, database tenant aktif | Penuh | `tenants:migrate` / `tenants:rollback` saja |

Konsekuensi yang dijaga suite isolasi:

- **Koneksi pusat tidak bisa membaca tabel klinis**, termasuk lewat nama
  berkualifikasi (`SELECT * FROM simklinik_klinik_a.users` → 1142). Kode pusat
  secara struktural tidak bisa membaca rekam medis (PRD §4.2). Sebelum S1-09
  koneksi pusat login sebagai root dan query itu **berhasil**.
- **Koneksi tenant tidak pernah jatuh ke kredensial admin.** Template koneksi
  tenant adalah `tenancy_admin`; tenant tanpa `db_username`/`db_password` ditolak
  (`TenantDatabaseConfig::connection()`), bukan diam-diam berjalan sebagai root.

User pusat dibuat oleh `make db-users` / langkah CI dari
`docker/mysql/central-user.sql` (idempoten).

> **Batas yang perlu diketahui:** kredensial `tenancy_admin` tetap berada di
> environment proses yang sama dengan web. Pemisahan ini menutup akses tidak
> sengaja dan query pusat yang salah arah, tetapi eksekusi kode arbitrer di
> server tetap bisa membaca kredensial admin. Memisahkan environment web dan
> worker provisioning adalah pekerjaan deploy (§20).

Kebijakan hak ada di `config/simklinik.php → database_grants`:

| Tabel | Hak user runtime |
|---|---|
| (bawaan) | `SELECT, INSERT, UPDATE, DELETE` |
| `audit_logs` | `SELECT, INSERT` — append-only |
| `migrations` | `SELECT` |
| `patients` | `SELECT, INSERT, UPDATE` — data klinis, tanpa `DELETE` |
| `patient_consents` | `SELECT, INSERT` — append-only |
| `sequences` | `SELECT, INSERT, UPDATE` — nomor yang terbit tidak terbit ulang |
| `queue_entries` | `SELECT, INSERT, UPDATE` — riwayat kunjungan, nomor batal tetap tercatat |
| `queue_displays` | `SELECT, INSERT, UPDATE` — token display dicabut, tidak dihapus |
| `satusehat_payload_archives` | `SELECT, INSERT, DELETE` — tidak pernah diubah; `DELETE` hanya untuk pemangkasan retensi (bukan rekam medis) |
| tabel klinis berikutnya | **wajib** tanpa `DELETE` — `AuditTrailTest` gagal kalau model `ClinicalModel` baru lupa didaftarkan |

`TenantDatabaseGrants::sync()` menerapkan kebijakan itu sebagai selisih (grant
yang kurang, revoke yang lebih). Ia berjalan otomatis setelah setiap
`tenants:migrate` dan `tenants:rollback` (event `DatabaseMigrated` /
`DatabaseRolledBack`), sehingga tabel baru langsung mendapat hak yang benar.
Tenant yang dibuat sebelum kebijakan ini (dengan hak level database) ikut
dirapikan pada migrasi berikutnya.

User MySQL baru dibuat **tanpa grant apa pun** dan baru mendapat hak per tabel
setelah migrasi pertama.

### 7.4 Aturan evolusi skema

Satu codebase melayani semua tenant. Kalau `tenants:migrate` gagal di tenant
ke-30, tenant itu tertinggal di skema lama sementara kodenya sudah baru. Karena
itu:

1. **Expand → deploy → backfill → contract.** Tambah kolom nullable di migrasi
   baru, deploy kode yang kompatibel dengan kedua bentuk, isi data, baru hapus
   yang lama di migrasi terpisah.
2. **Jangan menyunting migrasi yang sudah jalan.** Contohnya
   `add_account_fields_to_users_table` dibuat terpisah, walaupun belum ada
   tenant produksi.
4. **Tabel baru yang butuh hak berbeda dari bawaan** didaftarkan di
   `database_grants` di commit yang sama dengan migrasinya.
3. **Jangan `JOIN` lintas database** (misalnya ke master ICD-10 di pusat). Itu
   akan mengunci tenant ke server yang sama. Gabungkan di layer aplikasi.

### 7.5 Data pasien

**NIK** (`App\Support\Patients\Nik`). NIK **tidak punya digit checksum**:
strukturnya wilayah (6) + tanggal lahir (6, +40 untuk perempuan) + nomor urut (4).
Yang divalidasi: 16 digit, kode provinsi dikenal (termasuk empat provinsi Papua
2022), kabupaten/kecamatan bukan `00`, tanggal valid dan tidak di masa depan,
nomor urut bukan `0000`. Abad dipilih supaya tanggal lahir tidak di masa depan.
Tanggal lahir dan jenis kelamin hasil turunan NIK hanya **saran**:
ketidakcocokan dengan isian petugas adalah peringatan (data uji resmi SATUSEHAT
pun tidak cocok). Validasi kabupaten/kecamatan menunggu master wilayah di pusat.

**Invarian identitas** dijaga di `Patient::saving`, bukan hanya di form, supaya
job, impor, dan tinker tidak bisa menyimpan keadaan mustahil:

| Status | Syarat |
|---|---|
| `verified` | punya nomor IHS |
| `ihs_pending` | punya NIK (untuk dicari ulang) |
| `temporary` | tanpa NIK, alasan wajib (FR-M1.4) |

**Nomor rekam medis** (`MedicalRecordNumberGenerator`, FR-M1.5). Format per klinik
dari `tenant_settings.patient.mrn_format`, bawaan `RM-{YYYY}-{SEQ:5}`. Token:
`{YYYY}`, `{YY}`, `{SEQ:n}` (wajib, 3–10 digit). Format bertahun mengulang
nomor urut setiap tahun **menurut jam dinding klinik** (§7.6).

**Penghitung atomik** (`App\Support\Sequence`):

```sql
INSERT INTO sequences (name, value, updated_at) VALUES (?, LAST_INSERT_ID(1), NOW())
ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1), updated_at = NOW();
SELECT LAST_INSERT_ID();
```

Satu pernyataan, baris dikunci MySQL selama upsert; `LAST_INSERT_ID(expr)`
disimpan per koneksi. Diuji dengan **8 proses PHP paralel** yang masing-masing
mengambil 5 nomor → 40 nomor unik berurutan. Versi baca-lalu-tulis gagal di
test yang sama (uji mutasi).

**Label audit pasien** hanya nomor RM, tanpa nama: halaman log audit dibaca
`clinic_admin`, yang tidak berhak atas rekam medis (keputusan #9).

**Pendaftaran** (`/registration`, S2-04). Permission `patient.create` (dan
`consent.create` untuk menyimpan); bawaan hanya `registrar` dan
`medical_record_officer` (pendaftaran bagian unit rekam medis, sejak S2-04 juga
`consent.*`), **bukan** `clinic_admin` (keputusan #9).

```mermaid
sequenceDiagram
    participant B as Browser petugas
    participant L as POST /registration/lookup
    participant S as POST /registration
    B->>L: NIK
    L->>L: Nik::parse → pasien lama di klinik? → kartu pasien
    L->>L: SatusehatClient (interactive, 3 s)
    L-->>B: status, nama tersamar, kuitansi terenkripsi (tanpa IHS)
    B->>S: isian + kuitansi + persetujuan
    S->>S: buka kuitansi (klinik & NIK harus sama, ≤ 30 menit)
    S->>S: cocokkan nama tersamar → verified / ihs_pending + alasan
    S->>S: transaksi: patients + patient_consents
```

- **Simpan tidak pernah memanggil SATUSEHAT.** Hasil pencarian dibawa
  `NikLookupReceipt`: dienkripsi `APP_KEY`, mengikat id klinik + NIK, 30 menit.
  Nomor IHS tidak pernah sampai ke browser dan tidak bisa dikirim dari sana.
  Kuitansi yang tidak bisa dibuka → error "Cari sekali lagi", bukan diam-diam
  disimpan sebagai "belum dicari". Sebelum Simpan tidak ada yang ditulis ke
  database klinik selain arsip transport (NIK tersamar, tanpa badan respons).
- **IHS dipasang hanya kalau** SATUSEHAT menemukan tepat satu rekam IHS, nama
  tersamar cocok (`MaskedName`), dan nomor itu belum dipakai pasien lain di
  klinik. Selain itu `ihs_pending` dengan `ihs_pending_reason`:

  | Alasan | Arti | Selesai dengan retry (S2-08)? |
  |---|---|---|
  | `not_checked` | disimpan tanpa hasil pencarian | ya |
  | `not_found` | SATUSEHAT tidak menemukan | ya |
  | `unreachable` | jaringan / 5xx / jeda token | ya |
  | `integration_error` | kredensial belum diisi / ditolak, 4xx | setelah admin membetulkan |
  | `ambiguous` | lebih dari satu IHS aktif | tidak — ditinjau |
  | `name_mismatch` | nama tersamar tidak cocok | tidak — ditinjau |
  | `ihs_in_use` | IHS sudah milik pasien lain di klinik | tidak — ditinjau |

  `IhsPendingReason::needsReview()` memisahkan keduanya. Alasan dibuang
  otomatis begitu status bukan `ihs_pending` lagi (`Patient::saving`).
  Aturan pemasangan ada di `IhsMatcher`, dipakai bersama oleh pendaftaran dan
  pencarian ulang — keduanya tidak bisa berbeda pendapat.
- **Pencarian ulang terjadwal** (S2-08, keputusan #40). `satusehat:retry-ihs`
  tiap jam (menit 15) → satu `RetryPendingIhs` (`TenantAwareJob`,
  `ShouldBeUnique` per klinik) untuk setiap klinik **aktif** yang punya
  kredensial → `IhsRetrier`.
  - **Jadwal** (`IhsRetrySchedule`) diturunkan dari `ihs_attempts` +
    `ihs_checked_at`, tanpa kolom baru: jeda 1 j, 6 j, 24 j, lalu harian
    (`satusehat.ihs_retry.delays_minutes`). "Berhenti setelah 14 hari" =
    berhenti di percobaan ke-16. Amandemen NIK me-reset `ihs_attempts` ke 0,
    jadi jadwalnya mulai lagi. Hanya alasan tanpa `needsReview()` yang
    dicari ulang.
  - **Gangguan tingkat klinik** (tidak terjangkau, 5xx, jeda token,
    kredensial kosong/ditolak) menghentikan jalan **tanpa menyentuh pasien**:
    jatah percobaan tidak habis karena SATUSEHAT mati semalam. Jawaban tentang
    pasien (tidak ditemukan, ambigu, 4xx) dihitung satu percobaan.
  - **Batas per jalan**: 25 pasien (`per_run`) dan 20 detik (`max_seconds`,
    di bawah timeout 60 detik antrian `default`). Yang paling lama menunggu
    didahulukan, jadi sisanya paling depan di jalan berikutnya.
  - **Tulis dengan baris terkunci**, hanya kalau pasien masih `ihs_pending`
    dengan NIK yang sama seperti saat dicari — petugas bisa mengamandemen atau
    memverifikasi selama panggilan berjalan. Perubahan tercatat di audit tanpa
    aktor, kanal `queue`.
  - **Daftar "perlu tindakan"**: filter `status=needs_action` di daftar
    pasien = tertunda dengan alasan `needsReview()` ATAU jatah percobaan habis.
    Badge "perlu ditinjau" memakai aturan yang sama; detail pasien menampilkan
    jadwal pencarian berikutnya.
  - **Cari ulang manual**: tombol "Cari ulang di SATUSEHAT" di detail pasien
    (`POST /patients/{id}/ihs-lookup`, `patient.update`, batas laju
    `patient-lookup`). Profil interaktif; boleh untuk alasan apa pun dan
    walau jatah otomatis habis — ada petugas yang memutuskan. Gangguan
    tingkat klinik → pesan, pasien tidak disentuh.
  - **Amandemen nama** pasien `name_mismatch` → kembali `not_checked` dengan
    jatah baru (`ihs_attempts` 0), jadi jalan berikutnya langsung mencarinya.
    Alasan lain (ambigu, IHS dipakai) tidak berubah karena bukan soal nama.
  - Uji manual tanpa worker: `php artisan satusehat:retry-ihs --tenant=<slug> --sync`.
- **Pencocokan nama tersamar** (`MaskedName`): jumlah kata harus sama; kata
  bertanda `*` cocok kalau kata ketikan diawali huruf yang terlihat; tanpa `*`
  harus sama persis; tidak peka huruf besar dan tanda baca. Petugas yang
  menghilangkan gelar atau nama tengah sengaja **tidak** dianggap cocok.
  `resources/js/Lib/maskedName.ts` mencerminkannya hanya untuk petunjuk di layar.
- **Duplikat** (FR-M1.6): NIK sama → ditolak dengan nomor RM pasien yang ada
  (juga saat dua petugas menyimpan bersamaan: indeks unik). Mirip
  (`DuplicatePatientFinder`) = tanggal lahir sama + nama ≥ 85% mirip (tanpa
  sapaan/gelar, urutan kata diabaikan) + nama ibu ≥ 80% kalau kedua sisi
  punya → peringatan, simpan ulang dengan `confirm_duplicate`.
- **Persetujuan** (FR-M1.8): teks + versi dari `tenant_settings.patient.consent`
  (`{version, text}`), bawaan `simklinik.patient_consent`. Form mengirim versi
  yang ditampilkan; versi yang sudah berganti ditolak, supaya yang tercatat
  selalu teks yang benar-benar dibacakan.
- Pencarian dibatasi 30/menit per petugas per klinik (`throttle:patient-lookup`):
  ia memakai kredensial dan nama klinik di SATUSEHAT.

**Daftar & detail pasien** (`/patients`, S2-05, `patient.view`).

- **Satu kotak pencarian** (`PatientSearch`), ditafsirkan dari bentuknya:
  16 digit → NIK persis; 6–15 digit → awalan NIK atau bagian nomor RM; memuat
  angka → bagian nomor RM; selain itu → awalan setiap kata nama (`ami` →
  "Siti Aminah"). Filter tanggal lahir dan status identitas terpisah.
  Wildcard `%`/`_` diperlakukan sebagai teks.
- **Kinerja** (PRD §8.1, < 500 ms), diukur di laptop dev dengan 50.000 pasien
  di satu klinik: NIK/tanggal lahir/tanpa filter < 15 ms, nomor RM ± 25 ms, nama
  ± 40 ms. Pencarian nama dan bagian RM memindai tabel (`LIKE '% kata%'`);
  kalau klinik melewati ratusan ribu pasien, ganti dengan FULLTEXT ngram.
  Tanggal lahir dibandingkan langsung, bukan `whereDate()` — `DATE(kolom)`
  mematikan indeks.
- **Daftar tidak diaudit per baris** (keputusan #16), jadi ia hanya memuat yang
  perlu untuk memilih pasien: NIK **tersamar**, tanpa alamat dan telepon.
- **Detail dan form ubah** memakai `audit.access:patient` (dedup 60 detik). Id
  pasien klinik lain menjawab 404: pengikatan rute mencari di database klinik
  yang sedang aktif. Persetujuan hanya tampil dengan `consent.view`.
- **Amandemen identitas** (FR-M22.4, `patient.update`) lewat
  `ClinicalModel::amend()`: alasan minimal 10 karakter, satu baris `amended`
  dengan nilai sebelum/sesudah. Riwayatnya ditampilkan di detail pasien.
  Mengganti NIK melepas IHS lama dan mengembalikan pasien ke `ihs_pending`
  (`not_checked`); identitas sementara yang diberi NIK masuk jalur yang sama.
  NIK tidak bisa dikosongkan lewat amandemen.

**Antrian** (`queue_entries`, S2-06, FR-M2.1 – FR-M2.5).

- **Nomor per poli per hari** dari `Sequence` dengan nama
  `queue:<poli>:<tanggal-klinik>` (keputusan #37). "Reset harian" terjadi karena
  hari baru berarti penghitung baru — tidak ada job tengah malam. Tanggal
  menurut jam dinding klinik (§7.6): pukul 00.30 WITA sudah nomor 001.
  Kode tampil `prefix-nomor` dari `polyclinics.queue_prefix` (`A-007`; di atas
  999 ditulis utuh, `A-1000`). Unik `(queue_date, polyclinic_id, number)`
  sebagai penjaga terakhir. Diuji dengan 10 proses paralel × 2 nomor.
- **Satu nomor aktif per pasien per poli per hari.** Penerbitan mengunci baris
  pasien (`lockForUpdate`) lalu memeriksa nomor aktif, jadi klik ganda tidak
  menghasilkan dua nomor. Poli lain, atau poli yang sama setelah selesai/batal,
  boleh.
- **Status** (`QueueStatus`): `waiting → called → serving → done`, `called →
  no_show`, `waiting/called → cancelled`, dan `no_show → waiting` (pasien yang
  datang terlambat kembali dengan nomor yang sama). Aturan di enum;
  `QueueEntry::transitionTo()` mengunci baris dan memutuskan dari status di
  database, bukan dari salinan model pemanggil.
- **Prioritas** (`QueuePriority`, FR-M2.7): gawat darurat, lalu lansia / ibu
  hamil / disabilitas setara, lalu tanpa prioritas (`rank()`); dalam satu
  tingkat, nomor urut. Prioritas MUTLAK — belum ada selang-seling ("1 prioritas
  tiap 2 reguler") sampai klinik pilot memintanya. Scope `inCallOrder()`
  membangun `ORDER BY CASE` dari `rank()`, jadi SQL tidak bisa menyimpang dari
  enum. Usia ≥ 60 disarankan "Lansia" di pendaftaran bila
  `tenant_settings.queue.suggest_elderly_priority` (bawaan aktif); petugas tetap
  memilih. Prioritas hanya bisa diubah selama menunggu; perubahannya diaudit.
- **Layar petugas** (`/queue`, S2-07, `queue.view`; aksi `queue.update`): tab
  per poli aktif dengan jumlah menunggu, blok "dipanggil & dilayani", daftar
  menunggu dalam urutan panggil, dan 30 yang selesai hari ini. Polling Inertia
  3 detik dengan header `X-Passive-Refresh` (§9.1).
- **Panggil berikutnya** (`QueueCaller`, keputusan #38): dalam satu transaksi
  mengunci baris POLI sebagai mutex, lalu memilih kandidat teratas dengan
  `FOR UPDATE`, lalu `transitionTo(called)`. Kunci poli menjaga dua pemanggil
  (20 panggilan dari 5 proses paralel → 20 pasien berbeda); kunci kandidat
  menjaga pemanggil vs. petugas yang sedang membatalkan pasien teratas (diuji
  dengan proses yang menahan kunci). "Dipanggil" tidak bisa dipicu untuk nomor
  tertentu lewat endpoint transisi — tidak ada jalan pintas melompati gawat
  darurat. **Panggil ulang** (`recall()`) tidak mengubah status; ia memperbarui
  `called_at` dan `call_count` untuk display (S2-09).
- Model `ClinicalModel`: tanpa hard delete, setiap penerbitan dan perubahan
  status tercatat di jejak audit dengan label `Antrian A-001 <tanggal>`, tanpa
  nama pasien.
- **Dari Pendaftaran:** setelah simpan, halaman pindah ke
  `/registration?patient=<id>` (pasien di URL, bukan flash sesi, supaya error
  pengambilan nomor kembali ke pasien yang sama) → pilih poli (dengan jumlah
  yang menunggu) → karcis yang bisa dicetak (`.print-only-ticket`). Detail
  pasien menautkan ke langkah yang sama dan menampilkan riwayat antrian
  (`queue.view`).

**Display ruang tunggu** (`queue_displays`, S2-09, FR-M2.3, FR-M2.4,
keputusan #41).

- **Token per TV**, dibuat dan dicabut admin klinik di Pengaturan → Display
  (`clinic_setting.*`). Token 48 karakter acak; database menyimpan SHA-256-nya,
  URL lengkap tampil sekali. Dicabut = `revoked_at`, langsung ditolak pada
  polling berikutnya (layar berganti ke "Display ini tidak aktif").
- **`GET /display/{token}`** di dalam grup tenant (subdomain, status klinik,
  sesi) tetapi di luar `auth`. Token dicari di database klinik dari subdomain,
  jadi token klinik A di subdomain B tidak ditemukan. Pola rute
  `[A-Za-z0-9]{48}`; batas laju 60/menit per token (`queue-display`).
  `last_seen_at` diperbarui paling sering sekali per menit, tanpa audit.
- **Isi layar dibangun field per field**: per poli hanya kode nomor sekarang
  (dipanggil/dilayani) dan 4 nomor berikutnya dalam urutan panggil. Tanpa nama,
  nomor RM, id pasien, atau jenis prioritas — query-nya bahkan tidak memuat
  kolom `patient_id`. Diuji dengan memeriksa HTML respons.
- **Pengumuman**: antrian berstatus dipanggil dalam 2 menit terakhir, dengan
  kunci `<id>:<call_count>` — panggil ulang menghasilkan kunci baru. Browser
  menandai kunci yang sudah ada saat layar dibuka (tidak mengumumkan yang
  lama), lalu mengantre yang baru: chime WebAudio, kemudian Web Speech `id-ID`
  "Nomor antrian A, 7, silakan ke Poli Umum" kalau suaranya tersedia. Satu
  klik "Aktifkan suara & layar penuh" membuka kunci audio browser.
- Polling Inertia 2 detik (`only: board`), AC lag < 3 detik.

### 7.6 Waktu & zona waktu

Semua waktu **disimpan dalam UTC** (`config/app.php`, sengaja; `APP_TIMEZONE`
tidak dibaca). Batas "hari ini" (nomor antrian) dan "tahun ini" (nomor RM)
memakai `Tenant::timezone()`: `tenant_settings.clinic.timezone`, bawaan
`CLINIC_TIMEZONE` (`Asia/Makassar`). Contoh yang diuji: 1 Januari 00.30 WITA
adalah 31 Desember 16.30 UTC — server masih di tahun lama, klinik sudah tahun
baru, dan nomor RM mulai lagi dari 1.

---

## 8. Siklus hidup tenant

### 8.1 Diagram status

```mermaid
stateDiagram-v2
    [*] --> provisioning: tenant:create (register)
    provisioning --> active: semua langkah sukses
    provisioning --> [*]: langkah gagal → rollback penuh
    active --> read_only: tunggakan / migrasi
    read_only --> active
    active --> suspended
    read_only --> suspended
    suspended --> active
    active --> [*]: tenant:delete (ekspor dulu)
    read_only --> [*]: tenant:delete
    suspended --> [*]: tenant:delete
```

Perubahan status hanya lewat `TenantStatusChanger` (dipanggil panel vendor):

- Hanya `active`, `read_only`, dan `suspended` yang bisa dipilih operator
  (`TenantStatus::manual()`, `canTransitionTo()`). `provisioning` hanya dimasuki
  dan ditinggalkan `TenantProvisioner`. Menandai klinik yang sudah berjalan
  sebagai `provisioning` akan membuat rollback menganggapnya setengah jadi dan
  menghapusnya.
- Baris tenant dibaca ulang dengan `lockForUpdate()` sebelum diubah. Status yang
  tampil di layar operator bisa sudah basi.
- Alasan wajib diisi (min. 10 karakter) dan dicatat ke `vendor_activity_logs`
  bersama status lama dan baru.
- Berlaku pada request klinik berikutnya. Resolver tenant tidak di-cache, dan
  `EnsureTenantIsUsable` membaca status dari baris tenant di setiap request.
- UI menjelaskan bahwa tunggakan memakai `read_only`, bukan `suspended`
  (FR-M23.4), dan meminta konfirmasi sebelum menangguhkan.

### 8.2 Provisioning

```mermaid
sequenceDiagram
    autonumber
    actor Op as Operator
    participant Cmd as tenant:create
    participant P as TenantProvisioner
    participant Q as Redis queue
    participant W as Worker (ProvisionTenant)
    participant C as DB pusat
    participant M as MySQL server
    participant T as DB tenant
    participant W2 as Worker (default)
    participant Mail as SMTP

    Op->>Cmd: slug, nama, email admin
    Cmd->>Cmd: validasi (TenantSlug, unik, email)
    Cmd->>P: register()
    P->>C: INSERT tenants (provisioning) + domains
    Cmd->>Q: dispatch ProvisionTenant(id)
    loop polling tiap 250 ms
        Cmd->>C: baca status & provisioning_step
    end
    Q->>W: job
    W->>P: provision()
    P->>C: makeCredentials (db_name, db_username, db_password)
    P->>M: pastikan DB & user BELUM ada
    P->>C: provisioning_owns_database = true
    P->>M: CREATE DATABASE + CREATE USER (tanpa grant)
    P->>T: tenants:migrate (koneksi tenant_migrator)
    P->>M: TenantDatabaseGrants::sync — hak per tabel
    P->>T: tenants:seed (role, permission, poli) sebagai user runtime
    P->>T: buat admin
    P->>Q: dispatch SendUserInvitation (konteks tenant)
    P->>C: status = active
    Q->>W2: SendUserInvitation
    W2->>T: buat token undangan
    W2->>Mail: TenantAdminInvitation
    Cmd-->>Op: alamat, admin, database, durasi
```

Panel vendor memakai jalur yang sama: `register()` di request, lalu
`ProvisionTenant::dispatch()`. Validasinya satu sumber dengan `tenant:create`
(`TenantRegistrationRules`). Karena provisioning yang gagal menghapus baris
tenantnya sendiri, slug yang didaftarkan dari sebuah sesi panel dipantau di
sesi itu. Pesan kegagalan dari cache (lihat di bawah) ditampilkan sekali di
daftar klinik. Dengan antrian `sync`, kegagalan terlempar langsung ke request
dan dikembalikan sebagai pesan error.

Langkah-langkahnya (`TenantProvisioner::STEPS`): `create_database` → `migrate` →
`seed` → `create_admin` → `send_invitation` → `activate`. `ProvisionTenant`
berjalan di antrian `provisioning`. Langkah `send_invitation` hanya
**menjadwalkan** email di antrian `default`: SMTP yang tersendat di-retry sendiri
oleh job itu dan tidak membongkar klinik yang sudah siap. Setiap langkah yang
selesai memancarkan event `TenantProvisioningStepCompleted`.

**Rollback** (`TenantProvisioner::abandon()`):

- Dijalankan kalau langkah mana pun melempar exception, **atau** dari
  `ProvisionTenant::failed()` ketika worker di-kill karena timeout (saat blok
  `catch` tidak sempat berjalan).
- Database dan user MySQL hanya dihapus kalau `provisioning_owns_database`
  bernilai true. Flag ini baru diset **setelah** dipastikan nama database belum
  ada, sehingga database milik orang lain dengan nama bentrok tidak pernah
  terhapus.
- Baris tenant dihapus **tanpa** event model, supaya pipeline `TenantDeleted`
  tidak ikut menghapus database yang bukan milik kita.
- Pesan kegagalan disimpan di cache selama 10 menit agar bisa dibaca
  `tenant:create` yang sedang menunggu di proses lain.

Kredensial user MySQL:

- Username: `sk_<slug≤20>_<6 acak>`, maksimal 32 karakter.
- Password: 40 karakter **alfanumerik saja**. Manager paket menyisipkan password
  ke `CREATE USER … IDENTIFIED BY '…'` tanpa escaping.

### 8.3 Penghapusan

```mermaid
flowchart LR
    A[tenant:delete slug] --> B{--force?}
    B -- tidak --> C[Konfirmasi ya/tidak] --> D[Ketik ulang slug]
    B -- ya --> E
    D -->|cocok| E[TenantExporter::export]
    D -->|salah| Z[Batal]
    E -->|gagal| Z2[Batal, tidak ada yang dihapus]
    E --> F[Tenant::delete]
    F --> G[DeleteTenantDatabase<br/>DROP DATABASE IF EXISTS<br/>DROP USER IF EXISTS]
```

Arsip ekspor disimpan di `storage/app/private/tenant-exports/<slug>-<waktu>-<acak>.zip`
dengan izin `0600`. Isinya:

```
manifest.json         metadata tenant (tanpa kredensial), jumlah baris per tabel
schema.sql            SHOW CREATE TABLE semua tabel
tables/<tabel>.jsonl  satu baris JSON per record; nilai biner → {"$binary": base64}
```

Tidak ada flag untuk melewati ekspor, karena Permenkes 24/2022 mewajibkan
retensi rekam medis 25 tahun.

---

## 9. Autentikasi

Seluruh autentikasi hidup di **rute tenant**, karena tabel `users` ada di
database tenant. Guard yang dipakai adalah `web` (sesi) dengan provider
Eloquent `App\Models\User`.

| Aspek | Implementasi |
|---|---|
| Login | `LoginRequest` — pesan sama untuk email tak terdaftar dan password salah |
| Throttle login | 5 percobaan / 60 detik per **(tenant, email, IP)** |
| "Ingat saya" | Tidak ada. Komputer klinik dipakai bergantian |
| Session fixation | `session()->regenerate()` setelah login |
| Password | Min. 10 karakter, huruf + angka (`Password::defaults`) |
| Reset password | Broker `users`, tabel `password_reset_tokens`, **60 menit**, throttle per tenant |
| Undangan | Broker `invitations`, tabel `user_invitation_tokens`, **72 jam** |
| Lupa password | Jawaban **dan waktu respons** identik untuk email terdaftar dan tidak: request selalu hanya men-dispatch `SendPasswordResetLink` |
| Idle timeout | Bawaan 15 menit (`SESSION_IDLE_TIMEOUT`), per klinik lewat `tenant_settings.session.idle_timeout_minutes`, dijepit ke 5–120 |

### 9.1 Idle timeout — dua sisi

```mermaid
sequenceDiagram
    participant U as Pengguna
    participant B as Browser (useIdleLogout)
    participant S as Server (EnforceIdleTimeout)

    U->>B: mengetik / scroll / klik
    B->>B: catat aktivitas terakhir
    loop tiap 15 detik
        alt aktif & ≥60 detik sejak heartbeat
            B->>S: GET /session/heartbeat
            S->>S: perbarui last_activity_at
        else idle ≥ batas klinik
            B->>S: POST /logout {reason: idle}
            S-->>B: 302 /login + pesan
        end
    end
    Note over S: Setiap request juga memeriksa<br/>now − last_activity_at > batas
```

- **Sisi server** menjamin batas tetap berlaku walaupun JavaScript mati.
- **Sisi klien** memastikan layar berisi data pasien tidak tetap terbuka di meja
  yang ditinggal.
- **Heartbeat** menjaga form panjang (misalnya anamnesis) yang diketik tanpa
  pindah halaman agar tidak berujung logout saat disimpan.
- **Polling bukan aktivitas.** Layar yang memperbarui diri (antrian, S2-07)
  mengirim header `X-Passive-Refresh`: server tetap menolaknya bila sesi sudah
  idle, tetapi tidak memperbarui `last_activity_at`. Tanpa itu, layar antrian
  yang ditinggal terbuka di meja perawat tidak pernah logout dari sisi server.

### 9.2 Pengikatan sesi ke tenant

Cookie sesi terikat pada host (`SESSION_DOMAIN=null`). Selain itu,
`ScopeSessionToTenant` menyimpan `_tenant_id` di sesi. Kalau sebuah sesi dibawa
ke tenant lain, sesinya **dibakar** (`invalidate()`) dan request diteruskan
sebagai tamu, lalu kejadian itu dicatat sebagai warning di log.

> Middleware ini menggantikan `Stancl\Tenancy\Middleware\ScopeSessions`. Versi
> paket menjawab 403 tetapi membiarkan sesi utuh. Halaman 403 lalu me-resolve
> user dari sesi itu, sehingga identitas user ber-id sama di klinik lain bocor
> lewat props Inertia.

### 9.3 Login panel vendor

Operator vendor **bukan** pengguna klinik. Mereka tidak punya akun di database
klinik mana pun (PRD §4.2), dan staf klinik tidak bisa masuk ke panel.

| Aspek | Implementasi |
|---|---|
| Guard / provider | `vendor` (sesi) → `App\Models\VendorUser` di tabel pusat `vendor_users` |
| Host | Hanya `admin.<domain>`; rute terikat domain, cookie terikat host |
| Login | `VendorLoginRequest`, pesan generik, throttle 5/60 detik per (email, IP) dengan ruang kunci `vendor-login:` |
| Akun | Tanpa pendaftaran atau reset lewat web. `php artisan vendor:user <email>` membuat akun atau mengganti password-nya. Lokal: `operator@simklinik.test` / `password` dari `DatabaseSeeder` |
| Idle timeout | `EnforceIdleTimeout:vendor`, bawaan 30 menit (`VENDOR_IDLE_TIMEOUT`), plus `useIdleLogout` di `VendorLayout` |
| Jejak | `RecordVendorAuthActivity` mencatat event guard `vendor` ke `vendor_activity_logs`. Event guard `web` tetap ke jejak audit klinik (`AuditSecurityEvents`) |

**Pengikatan sesi dua arah.** `ScopeSessionToCentral` menandai sesi di host
admin dengan kunci yang sama dengan `ScopeSessionToTenant` (`_tenant_id`),
bernilai `central`:

```mermaid
flowchart LR
    V["Cookie panel vendor<br/>_tenant_id = central"] -->|dibawa ke klinik A| T[ScopeSessionToTenant]
    T -->|"central ≠ A → bakar"| G1[Tamu klinik A]
    K["Cookie klinik A<br/>_tenant_id = A"] -->|dibawa ke host admin| C[ScopeSessionToCentral]
    C -->|"A ≠ central → bakar"| G2[Tamu panel vendor]
```

Middleware tenant tidak perlu diubah sama sekali. Selain itu,
`HandleInertiaRequests` tidak pernah me-resolve guard `web` di luar tenancy.
Landing page pusat tidak punya penjaga sesi sendiri, dan guard `web` di sana
akan mencari tabel `users` di database pusat.

---

## 10. Otorisasi (RBAC)

### 10.1 Sumber kebenaran

Semua permission dan peran bawaan didefinisikan di
[`app/Support/Rbac/PermissionCatalog.php`](../app/Support/Rbac/PermissionCatalog.php):

- **92 permission** berpola `modul.aksi`. Aksi didefinisikan **per modul**
  (tidak ada `queue.sign`), termasuk modul yang belum dibangun.
- **8 peran bawaan** (FR-M21.1):

| Peran | Label | Cakupan singkat |
|---|---|---|
| `clinic_admin` | Admin Klinik | Pengguna, peran, audit, pengaturan, SATUSEHAT, laporan — **tanpa rekam medis** |
| `registrar` | Petugas Pendaftaran | Pasien (tanpa export/merge), consent, antrian, BPJS |
| `nurse` | Perawat | Anamnesis, TTV, KIA, imunisasi, PTM |
| `practitioner` | Dokter | Seluruh pelayanan klinis + break-glass |
| `pharmacist` | Apoteker | Resep (lihat), pelayanan resep, stok |
| `lab_staff` | Petugas Laboratorium | Permintaan & hasil lab |
| `cashier` | Kasir | Tagihan, tutup kas |
| `medical_record_officer` | Petugas Rekam Medis | Pasien (termasuk merge/export), resume, rujukan, laporan |

`RolesAndPermissionsSeeder` bersifat idempoten. Seeder ini menambah permission
baru, menyinkronkan permission peran **bawaan**, dan tidak menyentuh peran
**kustom**:

```bash
php artisan tenants:seed --class='Database\Seeders\RolesAndPermissionsSeeder' --force
```

### 10.2 Tiga titik penegakan

```mermaid
flowchart LR
    R["Rute<br/>permission:user.create"] --> P["Controller<br/>Gate::authorize → UserPolicy"] --> V["Validasi<br/>RoleAssignment::assignableBy"]
    FE["Frontend<br/>useCan() — hanya menyembunyikan menu"] -. bukan otorisasi .-> R
```

- Tidak ada `Gate::before` yang meloloskan admin untuk semua hal.
- **Anti-eskalasi** (`RoleAssignment`): seseorang hanya bisa memberikan peran
  yang permission **administratifnya** (`user`, `role`, `audit_log`,
  `clinic_setting`, `satusehat`) sudah ia miliki. Permission klinis tidak
  dihitung, supaya admin tetap bisa menugaskan dokter.
- `medical_record.break_glass` sengaja **tidak** dianggap administratif. Ini
  kewenangan klinis darurat yang (nanti) diaudit.

---

## 11. State proses & isolasi

Di PHP-FPM, satu request dilayani satu proses yang lalu mati. Namun **worker
antrian, perintah artisan multi-tenant, dan suite test** menjalankan banyak
tenant dalam satu proses. Singleton yang dibuat untuk tenant A akan dipakai
ulang untuk tenant B tanpa error.

| Singleton / mekanisme | Risiko jika tidak ditangani | Penanganan |
|---|---|---|
| `PermissionRegistrar` (spatie) | Peta permission tenant A disajikan untuk B (cache via `store()`, tanpa tag) | Kunci cache `spatie.permission.cache.tenant.<id>` + `initializeCache()` saat bootstrap & revert |
| `RateLimiter` | 5 login gagal di A mengunci email yang sama di B | Id tenant eksplisit di kunci throttle |
| Password broker | Token undangan tenant B tertulis ke database A | `forgetInstance('auth.password')` saat bootstrap & revert |
| Guard auth | User id 7 dari A dipakai di B | `forgetGuards()` saat kembali ke pusat |
| URL generator | `route()` di tenant gagal (parameter `{tenant}` kosong) | `URL::defaults(['tenant' => slug])` |
| Koneksi `tenant_migrator` | Migrasi tenant B berjalan di database tenant A | Didefinisikan ulang + `DB::purge()` saat bootstrap, dihapus saat revert |
| Konteks tenant di worker | Job klinik A berjalan dengan database klinik B | `QueueTenancyBootstrapper` + verifikasi di `TenantAwareJob` (§13) |

Semua penanganan ini ada di
`TenancyServiceProvider::resetProcessStateOnTenantSwitch()`.

> **Aturan untuk kode baru:** setiap paket yang menyimpan state di singleton,
> atau yang memanggil `Cache::store()`/`driver()` langsung, harus diperiksa
> terhadap tabel di atas. Tambahkan test isolasinya di
> `tests/Feature/TenantIsolationTest.php` **sebelum** memperbaiki.

---

## 12. Audit trail

Memenuhi PRD M22 (FR-M22.1–FR-M22.4). Jejak audit hidup di tabel `audit_logs`
**di database setiap klinik**, bukan di pusat, sehingga ikut terekspor, ikut
terisolasi, dan tidak pernah terbaca oleh vendor dari konteks pusat.

### 12.1 Apa yang dicatat

| Sumber | Kejadian | Di mana |
|---|---|---|
| Model ber-trait `Auditable` (`User`, `Polyclinic`, semua `ClinicalModel`) | `created`, `updated`, `deleted`, `amended` + nilai sebelum/sesudah | `App\Models\Concerns\Auditable` |
| Event autentikasi Laravel | `login`, `logout` (+ alasan: manual / idle klien / idle server), `login_failed` (+ email yang dicoba), `lockout`, `password_reset` | `App\Listeners\AuditSecurityEvents` |
| Undangan | `invitation_accepted` | `AcceptInvitationController` |
| Event spatie (`events_enabled`) | `role_assigned`, `role_revoked` | `AuditSecurityEvents` |
| Exception handler | `access_denied` (hanya pengguna yang sudah login) | `bootstrap/app.php` |
| `ScopeSessionToTenant` | `session_rejected` — dicatat di klinik yang **dituju** | middleware |
| Middleware `audit.access` | `viewed` — akses baca satu rekam medis | `LogRecordAccess` |

Setiap baris membawa: aktor (id + label salinan), subjek (tipe, id, label
salinan), kanal (`http`/`queue`/`console`), `request_id`, IP, dan user agent
(khusus kanal http).

Yang **tidak** dicatat: nilai kolom rahasia (`password`, `remember_token`,
`token`, `db_password` → `[disamarkan]`, tetapi faktanya berubah tetap
tercatat), `created_at`/`updated_at`, `last_login_at` (sudah tercatat sebagai
`login`), dan pembukaan halaman log audit itu sendiri.

### 12.2 Append-only

```mermaid
flowchart LR
    A["AuditLog::update/delete"] -->|LogicException| X1[ditolak aplikasi]
    B["DB::table('audit_logs')->delete()"] -->|1142 command denied| X2[ditolak MySQL]
    C["TRUNCATE / DROP TABLE"] -->|1142 command denied| X2
```

Penegak utamanya adalah hak MySQL (§7.3), bukan kode. Tinker, query mentah, dan
celah SQL injection semuanya berjalan sebagai user runtime yang tidak memegang
`UPDATE`/`DELETE` atas tabel ini. Satu-satunya yang bisa mengubah baris audit
adalah admin MySQL di luar aplikasi (lihat §20: rantai hash).

### 12.3 Akses baca rekam medis

```php
Route::get('/patients/{patient}', …)->middleware('audit.access:patient');
```

- Dipasang di rute yang membuka **satu** rekam medis, bukan di rute daftar.
  Mencatat setiap baris daftar pasien menghasilkan ratusan baris per halaman
  tanpa menjawab pertanyaan saat sengketa: *siapa yang membuka rekam medis ini?*
- Hanya respons **2xx** yang dicatat sebagai `viewed`. Penolakan oleh policy di
  dalam controller tercatat sebagai `access_denied`.
- Akses berulang oleh orang yang sama atas rekam medis yang sama dalam
  `AUDIT_ACCESS_DEDUP_SECONDS` (bawaan 60) dicatat sekali. Deduplikasi tidak
  atomik; dua request yang benar-benar bersamaan bisa menulis dua baris, dan
  kelebihan catat adalah arah kesalahan yang aman.

### 12.4 Data klinis tanpa hard delete

Semua model klinis (Sprint 2) **wajib** mewarisi `App\Models\ClinicalModel`.

| Jalan menghapus | Penolak |
|---|---|
| `$model->delete()`, `forceDelete()`, `Model::destroy()` | `HardDeleteForbiddenException` |
| `Model::where(…)->delete()`, `->truncate()` | `ClinicalBuilder` |
| `DB::table('…')->delete()` | MySQL — tabel didaftarkan tanpa `DELETE` |

Lapis ketiga dijaga test: setiap subkelas `ClinicalModel` yang tabelnya masih
boleh `DELETE` membuat suite gagal.

Koreksi dilakukan dengan `amend($perubahan, $alasan)`. Alasan wajib (minimal 10
karakter) dan kejadiannya dicatat sebagai `amended` beserta nilai lama dan baru.
`update()` biasa tetap diizinkan dan dicatat sebagai `updated`; aturan "record
yang sudah final hanya boleh diamandemen" (FR-M3.8) adalah logika domain
Sprint 2.

### 12.5 Batas yang perlu diketahui

Event model tidak berbunyi untuk `saveQuietly()`, `Model::withoutEvents()`, dan
update massal lewat query builder. Pemakaiannya adalah pilihan sadar yang harus
terlihat di code review.

---

## 13. Antrian & worker

### 13.1 Topologi

| Antrian | Supervisor Horizon | Isi | Timeout | Tries |
|---|---|---|---|---|
| `provisioning` | `supervisor-provisioning` (1 proses) | `ProvisionTenant` | 180 s | 1 |
| `default` | `supervisor-tenant` (auto-balance) | `SendUserInvitation`, `SendPasswordResetLink`, (S2) sinkronisasi SATUSEHAT | 60 s | 3 |

`retry_after` Redis = **240 detik**, dan harus selalu lebih besar dari timeout
terlama. Kalau tidak, Redis menyerahkan job yang masih berjalan ke worker kedua
(dua provisioning bersamaan untuk satu klinik). Invarian ini dijaga dua kali:
test untuk nilai bawaan, dan `QueueTimeoutGuard` yang **menolak menjalankan
worker** (`horizon`, `queue:work`, …) kalau `.env` melanggarnya.

`after_commit` aktif: job yang di-dispatch di dalam transaksi baru masuk antrian
setelah commit.

### 13.2 `TenantAwareJob`

```mermaid
sequenceDiagram
    participant R as Request klinik A
    participant Q as Redis
    participant W as Worker (konteks terakhir: klinik B)
    participant T as TenantAwareJob

    R->>T: dispatch(new KirimEncounter($encounter))
    T->>T: __serialize: tenantId = A
    R->>Q: payload {tenant_id: A, tags: [tenant:klinik-a], request_id}
    Q->>W: job
    W->>W: JobProcessing → initialize tenancy A
    W->>T: unserialize (model di-restore dari DB A)
    T->>T: handle(): konteks aktif == A ? lanjut : TenantContextMismatchException
    T->>T: handleForTenant(...)
    W->>W: JobProcessed → kembali ke konteks sebelumnya
```

Jaminannya:

1. Tenant pemilik ditangkap **saat serialisasi**. Subkelas tidak perlu memanggil
   `parent::__construct()`, dan dispatch dari konteks pusat langsung gagal.
2. Tenancy di worker diinisialisasi **sebelum** model di properti job
   di-restore, sehingga `Encounter $encounter` dibaca dari database yang benar.
3. Konteks diverifikasi sebelum `handleForTenant()`. Kalau tidak cocok, job
   gagal keras tanpa efek samping. Sistem **tidak** mencoba "memindahkan"
   konteks, karena model di properti mungkin sudah di-restore dari database
   yang salah.

Job pusat (misalnya `ProvisionTenant`) memakai `ShouldQueue` biasa dan berjalan
tanpa tenancy; `QueueTenancyBootstrapper` mengakhiri konteks tenant yang
tertinggal sebelum job pusat berjalan.

### 13.3 Aturan untuk job baru

- **Jangan menaruh rahasia di properti job.** Horizon menampilkan payload.
  Token undangan dan reset password dibuat **di dalam** worker; payload hanya
  berisi identitas user atau email. Ini bukan soal kerapian: operator vendor
  yang membaca token dari Horizon bisa mengambil alih akun klinik, padahal
  vendor tidak boleh punya akses ke data klinis (PRD §4.2).
- **Dispatch di dalam `$tenant->run()` memakai closure berblok**, bukan arrow
  function. `fn () => Job::dispatch()` mengembalikan `PendingDispatch` yang baru
  di-dispatch setelah `run()` selesai, alias tanpa konteks tenant.
  `TenantAwareJob` membuat kesalahan ini gagal keras.
- Notifikasi berisi token dikirim dengan `notifyNow()` dari dalam job, bukan
  sebagai notifikasi ter-queue kedua.

### 13.4 Observabilitas

- Setiap job yang di-dispatch dari dalam klinik mendapat tag `tenant:<slug>`
  (hook `Queue::createPayloadUsing` di `AppServiceProvider`), termasuk job yang
  tidak kita tulis sendiri.
- Baris audit dari worker bertanda kanal `queue` dan membawa `request_id`
  request pemicunya.
- Dashboard Horizon hanya di `admin.<domain>/horizon`, dijaga **login
  vendor** (`auth:vendor`). Tamu diarahkan ke login panel, juga di `local`,
  berbeda dengan bawaan Horizon. Gate Horizon (`HorizonServiceProvider`) hanya
  meloloskan `VendorUser` di guard `vendor`, jadi dashboard tetap tertutup kalau
  middleware itu tercabut dari konfigurasi.

### 13.5 Integrasi SATUSEHAT

Catatan API yang terverifikasi (endpoint, rate limit, bentuk respons, pasien uji)
ada di [`docs/satusehat-sandbox.md`](satusehat-sandbox.md). Endpoint di
`config/satusehat.php`.

```mermaid
flowchart LR
    T["tenant()->satusehatCredential()<br/>(DB pusat, secret terenkripsi)"] --> C[SatusehatClient]
    C -->|token| P["SatusehatTokenProvider<br/>cache: satusehat:token:&lt;tenant&gt;:&lt;env&gt;:&lt;sidik client_id&gt;"]
    P -->|POST accesstoken| O[(SATUSEHAT OAuth2)]
    C -->|GET/POST FHIR| F[(SATUSEHAT FHIR R4)]
    C --> A["satusehat_payload_archives<br/>(DB klinik)"]
```

**Kredensial** (FR-M0.1) diisi `clinic_admin` di Pengaturan → SATUSEHAT
(`satusehat.view` / `satusehat.update`). Client Secret tidak pernah dikirim balik
ke browser; Client ID ditampilkan tersamar. Perubahan kredensial dicatat di jejak
audit klinik dengan secret disamarkan dan Client ID tersamar seperti di layar
(`••••••••c91`, sejak S2-10 — sebelumnya utuh), membatalkan status terverifikasi, dan
membuang token lama. "Uji koneksi" membaca `Organization/{organization_id}`:
satu panggilan membuktikan SATUSEHAT terjangkau, kredensial diterima, dan
Organization ID cocok, dengan pesan berbeda untuk tiap penyebab. Gangguan
sementara tidak mencabut status terverifikasi.

**Token** (FR-M0.2):

- Kunci cache memuat **id tenant**, environment, dan sidik `client_id`, lewat
  `Cache::store()` — sengaja tidak bergantung pada tag tenant (§4.2, §11).
- Waktu kedaluwarsa disimpan di dalam nilai dan diperiksa dengan jam aplikasi;
  TTL Redis hanya cadangan.
- SATUSEHAT hanya mengizinkan **satu percobaan per menit setelah token ditolak**
  dan memblokir pembuatan token yang terlalu sering. Karena itu kegagalan
  di-cache 60 detik (`BACKING_OFF`), permintaan token dikunci per kredensial
  (`Cache::lock`), dan "Uji koneksi" memakai token yang ada.

**Klien** (`SatusehatClient`) — satu-satunya jalan ke SATUSEHAT:

| Aturan | Implementasi |
|---|---|
| Hanya di konteks klinik pemilik kredensial | `forCurrentTenant()` hanya di dalam tenancy; setiap panggilan memeriksa `tenant()` = pemilik kredensial, **sebelum** mengirim atau mengarsipkan apa pun |
| Batas waktu eksplisit | Profil `interactive` (2 s koneksi / 3 s total, tanpa retry) untuk layar petugas; `background` (3 s / 10 s, 2 retry) untuk job. Diuji dengan server HTTP lokal yang menahan 10 detik |
| Retry | Hanya gangguan jaringan dan 5xx, backoff 250 ms × 2ⁿ; tidak untuk 4xx |
| 401 | Token dibuang dan diminta ulang **sekali** |
| Pesan | `SatusehatException` dengan `reason` (`invalid_credentials`, `backing_off`, `unreachable`, `unavailable`, `not_found`, `rejected`, `not_configured`) dan pesan Bahasa Indonesia; `isTransient()` memisahkan yang layak dicoba ulang |
| Arsip | Setiap panggilan, berhasil maupun gagal, ke `satusehat_payload_archives` di database klinik. Tanpa header. Pencarian NIK diarsipkan **tanpa badan respons** dan dengan NIK tersamar (`************0001`), karena belum ada persetujuan pasien |
| Retensi | `satusehat:prune-archives` setiap hari 02.30 WITA, 90 hari (`SATUSEHAT_ARCHIVE_RETENTION_DAYS`) |

**Pencarian Patient by NIK** (terverifikasi di sandbox): hanya nomor IHS yang
bisa dipakai — nama ikut disamarkan (`maskedName`, tidak pernah disimpan sebagai
nama pasien), tanpa tanggal lahir/jenis kelamin/alamat. Satu NIK bisa
mengembalikan banyak resource Patient (terukur sampai 40); hanya rekam yang
`active: true` **dan** membawa identifier `ihs-number` yang dihitung. Nol →
tidak ditemukan, satu → dipakai, lebih dari satu → `AMBIGUOUS`, tidak pernah
memilih. Data sandbox bisa diubah pengguna lain, jadi nama tersamar dicocokkan
dengan nama yang diketik sebelum IHS dipasang (§7.5, Pendaftaran).

**Tiruan** (`FakeSatusehat`) meniru hanya host SATUSEHAT, dengan bentuk respons
yang terekam dari sandbox: secret memuat "salah" → 401, Organization
`tidak-ada…` → 404, sepuluh NIK pasien uji resmi ditemukan, `down()` → koneksi
gagal. Aktif di lokal lewat `SATUSEHAT_FAKE=true`, tidak pernah di produksi.

---

## 14. Lapisan keamanan

| Ancaman | Kontrol |
|---|---|
| Membaca data klinik lain | Database terpisah + grant MySQL per tenant + pemisahan rute |
| Kode pusat / panel vendor membaca rekam medis | Koneksi pusat login sebagai user tanpa hak atas database klinik |
| Pencurian cookie lintas klinik | Cookie terikat host + `ScopeSessionToTenant` membakar sesi asing |
| Kredensial database bocor lewat dump | `db_password` terenkripsi dengan `APP_KEY` (di environment, bukan database) |
| Brute force login | Throttle per (tenant, email, IP) |
| Enumerasi staf klinik | Pesan login & lupa password seragam |
| Eskalasi hak lewat `user.create` | `RoleAssignment` |
| Layar ditinggal terbuka | Idle logout server + klien |
| SQL injection lewat password MySQL | Password generator alfanumerik |
| Informasi internal di halaman error | 404/403 yang ramah; pesan Laravel/spatie tidak diteruskan |
| Penghapusan data tanpa jejak | Ekspor wajib sebelum `tenant:delete` |
| Rollback menghapus data orang lain | Flag kepemilikan database |
| Pemalsuan / penghapusan jejak audit | `audit_logs` hanya `SELECT, INSERT` bagi user runtime |
| Hard delete data klinis | `ClinicalModel` + `ClinicalBuilder` + hak MySQL tanpa `DELETE` |
| SQL injection berujung `DROP`/`ALTER` | User runtime tanpa hak DDL; migrasi lewat `tenant_migrator` |
| Job klinik A di konteks klinik B | `QueueTenancyBootstrapper` + verifikasi `TenantAwareJob` |
| Token akun terlihat di dashboard antrian | Token dibuat di dalam worker, tidak pernah di payload |
| Enumerasi staf lewat waktu respons | Lupa password selalu hanya men-dispatch job |
| Job berjalan ganda | `retry_after` > timeout terlama, ditegakkan saat worker start |
| Dashboard antrian terbuka | Horizon di domain admin, login vendor + gate yang hanya menerima `VendorUser` |
| Staf klinik masuk ke panel vendor (atau sebaliknya) | Guard, provider, dan tabel pengguna terpisah; rute panel terikat host admin |
| Cookie dipindah antara panel vendor dan klinik | `ScopeSessionToCentral` ↔ `ScopeSessionToTenant` membakar sesi milik sisi lain |
| Panel vendor membaca data klinis | Panel hanya memakai koneksi pusat (diuji: tak satu pun query lewat koneksi lain); koneksi pusat tidak berhak atas database klinik |
| Daftar klien terbaca publik | Landing page tidak lagi menampilkan registry tenant |
| Status klinik diubah tanpa jejak | `TenantStatusChanger` wajib alasan, mencatat pelaku dan status lama/baru |

⏳ Belum ada: 2FA (FR-M21.5, termasuk operator vendor), enkripsi arsip ekspor,
TLS/HTTPS di staging (S1-11), dan pemeriksaan password bocor
(`uncompromised()` sengaja dimatikan karena memanggil API eksternal).

---

## 15. Frontend

```
resources/js/
├── app.tsx                 entry Inertia; resolve halaman dari Pages/**
├── types/index.d.ts        SharedProps — kontrak props bersama dari server
├── Lib/
│   ├── permissions.ts      useCan()
│   ├── useIdleLogout.ts    idle logout + heartbeat
│   ├── maskedName.ts       cermin MaskedName (petunjuk layar saja)
│   ├── format.ts           formatDate (tanggal kalender), formatDateTime
│   └── utils.ts            cn()
├── Layouts/
│   ├── AppShell.tsx        header, navigasi berbasis permission, banner read-only, flash
│   ├── GuestLayout.tsx     halaman login/reset/undangan
│   └── VendorLayout.tsx    panel vendor: navigasi Klinik/Antrian, idle logout operator
├── Components/             StatusBadge, IdentityBadge, Pagination, Flash, ui/Button, ui/Field
└── Pages/
    ├── Central/Home.tsx    landing publik, tanpa daftar klinik
    ├── Vendor/{Login}.tsx, Vendor/Tenants/{Index,Create,Show}.tsx
    ├── Tenant/Dashboard.tsx
    ├── Auth/{Login,ForgotPassword,ResetPassword}.tsx
    ├── Users/{Index,Create}.tsx
    ├── AuditLogs/Index.tsx
    ├── Registration/Create.tsx   pendaftaran: Cari NIK → isian → persetujuan
    ├── Patients/{Index,Show,Edit}.tsx   daftar, detail (diaudit), amandemen identitas
    ├── Queue/Index.tsx       layar petugas antrian per poli (polling pasif)
    ├── Display/{Show,Unavailable}.tsx   display ruang tunggu (tanpa login, suara)
    ├── Settings/Displays.tsx token display ruang tunggu
    └── Errors/{TenantNotFound,TenantSuspended,TenantProvisioning,Forbidden}.tsx
```

**Props bersama** (`HandleInertiaRequests::share`):

```ts
{
  appName: string
  auth: { user: User | null; permissions: string[]; roles: {name, label}[] }
  tenant: { slug, name, status, statusLabel, readOnly, idleTimeoutMinutes } | null
  vendor: { id, name, email, idleTimeoutMinutes } | null   // hanya di host admin
  flash: { status, success, error }
}
```

Aturan:

- Halaman **tidak boleh** mengirim prop bernama `tenant`. Prop halaman menimpa
  prop bersama, sehingga penanda `readOnly` dan banner peringatannya akan hilang
  diam-diam.
- Link dan form memakai path relatif (`/users`), bukan Ziggy. Host sudah
  menentukan tenant (atau panel vendor).
- Panel vendor memakai `/logout` dan `/session/heartbeat` dengan path yang sama
  dengan aplikasi klinik, supaya `useIdleLogout` bekerja di keduanya.
- Daftar dan detail klinik di panel me-*poll* (`usePoll`, 2 detik) hanya selama
  ada klinik berstatus `provisioning`.

---

## 16. Strategi testing

| Suite | Isi |
|---|---|
| `tests/Unit/TenantStatusTest.php` | Aturan akses per status |
| `tests/Unit/PermissionCatalogTest.php` | Integritas katalog |
| `tests/Feature/CentralSchemaTest.php` | Enkripsi kredensial, UUID v7, penamaan DB |
| `tests/Feature/TenantRoutingTest.php` | Pemisahan rute, status tenant, 404 |
| `tests/Feature/TenantIsolationTest.php` | **Aset paling berharga — gerbang CI** (grup `isolation`). Tujuh butir S1-09 + celah yang pernah ditemukan (§16.1) |
| `tests/Feature/TenantProvisioningTest.php` | Provisioning, rollback per langkah, grant MySQL, ekspor & hapus |
| `tests/Feature/TenantAuthTest.php` | Login lintas tenant, replay cookie, throttle, idle, reset, undangan |
| `tests/Feature/RbacTest.php` | Peran bawaan, cache permission lintas tenant, 403, anti-eskalasi |
| `tests/Feature/AuditTrailTest.php` | Append-only di level MySQL, tanpa DDL, jejak perubahan & autentikasi, hard delete klinis, akses baca, halaman audit |
| `tests/Feature/TenantQueueTest.php` | Dispatch dari pusat, tag Horizon, token tidak di payload, `retry_after`, akses Horizon lewat login vendor |
| `tests/Unit/NikTest.php` | Struktur NIK, termasuk sepuluh NIK pasien uji resmi sandbox |
| `tests/Feature/SatusehatTest.php` | Token (cache, kedaluwarsa, jeda setelah ditolak, 401), klien (retry, batas waktu dengan server lambat sungguhan, arsip tersamar, penjaga konteks), pemangkasan arsip, Pengaturan → SATUSEHAT |
| `tests/Feature/PatientTest.php` | Nomor RM (format, tahun menurut zona klinik, 8 proses paralel), larangan hapus di level MySQL, invarian identitas, NIK ganda, label audit, UUID v7 |
| `tests/Feature/VendorPanelTest.php` | Login vendor terpisah dari login klinik, throttle, idle, daftar/detail tanpa kredensial DB, pembuatan klinik lewat job provisioning, kegagalan provisioning, perubahan status & aturannya, `vendor:user` |
| `tests/Fixtures/` | `ClinicalNote` (model klinis tiruan) dan job tiruan |
| `tests/Support/helpers.php` | Helper lintas berkas (login lewat cookie, worker, koneksi admin, `expectDenied`) |

### 16.1 Suite isolasi tenant

`tests/Feature/TenantIsolationTest.php` adalah satu tempat yang membuktikan
isolasi. Test isolasi yang sebelumnya tersebar di berkas fitur **dipindahkan**
ke sini (bukan disalin), supaya tidak ada dua versi yang menyimpang.

| # | Butir (Sprint 1 §S1-09) | Bukti |
|---|---|---|
| 1 | Model tenant A tidak terlihat dari B | Baris & email per klinik; database dan user MySQL berbeda; user MySQL A ditolak membaca database B |
| 2 | Sesi/login tidak menyeberang | Kredensial A ditolak di B; cookie A diputar ulang ke B → tamu, tanpa identitas bocor lewat props, cookie hangus |
| 3 | Cache tidak bertabrakan | Kunci sama, nilai berbeda per klinik; pusat tidak melihat keduanya |
| 4 | Job di konteks yang benar | Job A/B/A di **worker Redis sungguhan** yang semula di konteks B, atas record ber-id sama; mismatch konteks gagal tanpa efek samping |
| 5 | Berkas terpisah | Unggahan & disk `local`/`public` di A tidak terlihat di B maupun pusat; berkas fisik di bawah `storage/tenant<id>` |
| 6 | Migrasi baru di semua tenant | Migrasi sementara terpasang di tiga tenant **dan** tenant yang dibuat sesudahnya, dengan hak runtime tersinkron; kegagalan di satu tenant melempar keras dan tuntas setelah dijalankan ulang |
| 7 | Koneksi pusat tak bisa query tabel klinis | Nama tabel berkualifikasi, `CREATE DATABASE`, `mysql.user` ditolak MySQL; tenant tidak pernah memakai kredensial admin |
| 8 | Celah yang pernah ditemukan | Throttle login lintas klinik, cache permission spatie, role kustom, broker password di satu proses, jejak audit per klinik |
| 9 | Panel vendor (S1-10) | Cookie vendor di klinik dan cookie klinik di panel/Horizon/landing → tamu, sesi dihapus dari store; status klinik A tidak menyentuh B; panel hanya mengirim query lewat koneksi pusat |
| 10 | SATUSEHAT & pasien (S2, S2-10) | Job lookup A/B/A di **worker Redis sungguhan** yang semula di konteks B: setiap panggilan FHIR membawa token klinik pemiliknya, request `Organization/{id}` membawa organisasi DAN token klinik yang sama, permintaan token membawa Client ID/Secret pemiliknya, arsip di database pemiliknya. **Client ID sama di dua klinik, secret B dicabut** → job B gagal, tidak menumpang token A (uji mutasi kunci cache wajib merah). Tabel Sprint 2 (`patients`, `patient_consents`, `queue_entries`, `queue_displays`, `satusehat_payload_archives`, `sequences`) klinik A ditolak MySQL dari klinik B dan dari pusat. Client ID, Secret, dan access token tidak muncul di 10 halaman (props Inertia), payload job, rekaman Horizon, maupun arsip. Retry IHS, antrian, token display, dan pasien per klinik |

Aturan: celah isolasi baru → test di sini dulu, pastikan gagal, baru perbaiki.

### 16.2 CI

`.github/workflows/tests.yml`, di MySQL 8.4 + Redis 7 sebagai service:

```mermaid
flowchart LR
    push[push / PR] --> lint[Lint<br/>Pint · tsc]
    push --> iso[Isolasi tenant<br/>--group=isolation]
    iso -->|lulus| full[Suite lengkap<br/>--exclude-group=isolation]
```

Setiap job memulai dari checkout bersih: `composer install`, `npm ci`,
`npm run build` (halaman Inertia dirender lewat `@vite`), `.env.example` →
`.env`, dan user MySQL pusat dari `docker/mysql/central-user.sql`. Langkah yang
sama disimulasikan di salinan repo tanpa `vendor`, `node_modules`, `.env`, dan
build sebelum workflow ini di-commit.

Agar benar-benar menjadi gerbang, ketiga job perlu dijadikan *required status
check* di proteksi branch `main`. Pengaturan itu ada di GitHub, bukan di repo.

Prinsip:

- **MySQL dan Redis sungguhan**, bukan SQLite atau driver `array`. Driver
  `array` memberi hijau-palsu untuk isolasi cache dan sesi.
- **Tanpa `RefreshDatabase`.** `CREATE DATABASE` memicu implicit commit dan
  mematahkan transaksi pembungkusnya. Pembersihan dilakukan eksplisit per test,
  ditambah sapuan database/user yatim di awal proses.
- **Tenant test dibuat lewat provisioner sungguhan** (`TestCase::createTenant`).
- **Prefix terpisah** (`simklinik_test_`, `skt_`, Redis DB 15) supaya test tidak
  pernah menyentuh data dev.
- **`freshProcess()`** mensimulasikan request dari proses PHP baru: tenancy
  diakhiri, guard dilupakan, dan isi sesi dikosongkan.
- **Kontrol positif** di test negatif. Contohnya, cookie yang ditolak di klinik
  B dibuktikan dulu valid di klinik A.
- **Uji mutasi** untuk setiap pertahanan: buang pertahanannya, lalu pastikan ada
  test yang gagal.
- **Menulis sungguhan, bukan membandingkan string.** Test berkas sebelumnya
  hanya membandingkan hasil `storage_path()`; test koneksi pusat hanya
  memeriksa `hasTable('users')`. Keduanya lolos di atas isolasi yang tidak
  ada. Bukti isolasi kini selalu mencoba melakukan hal yang dilarang.
- **Jebakan id kembar.** Test isolasi sengaja memakai record ber-id sama di dua
  tenant (admin id 1, poli UMUM id 1). Kode yang salah konteks tidak gagal di
  sana; ia diam-diam menyentuh milik klinik lain.
- **Worker sungguhan** untuk bukti konteks antrian: antrian bawaan test tetap
  `sync`, tetapi test kritis memakai koneksi `redis` dan menjalankan
  `queue:work` setelah memosisikan proses di konteks tenant lain.

> Jebakan yang pernah terjadi: redirect login yang gagal (`back()` tanpa
> referer) dan login yang sukses sama-sama menuju beranda. Asersi login wajib
> memakai `assertSessionHasNoErrors()` + `assertAuthenticated()`, bukan hanya
> `assertRedirect()`.

> Jebakan kedua (ditemukan S2-03): `expect($x)->not->toContain('DELETE', $pesan)`
> **selalu lulus**. Argumen kedua `toContain()` adalah needle kedua, bukan pesan,
> dan `not` atas "memuat semua needle" benar selama pesannya tidak ada di
> `$x`. Penjaga hak `DELETE` model klinis di `AuditTrailTest` diam-diam tidak
> pernah berbunyi sejak S1-07 sampai uji mutasi menangkapnya. Untuk pesan
> kustom, pakai asersi yang memang menerimanya (`toBeFalse($pesan)`).

> Jebakan ketiga: `fn () => Job::dispatch()` di dalam `$tenant->run()` men-dispatch
> **setelah** tenancy berakhir (PendingDispatch dihancurkan di luar closure).
> `TenantAwareJob` menolaknya. Selalu pakai closure berblok.

---

## 17. Lingkungan pengembangan

```mermaid
flowchart LR
    subgraph Host
        serve["php artisan serve :8000"]
        vite["Vite dev server"]
        listen["horizon:listen"]
    end
    subgraph Docker["docker-compose"]
        mysql[("mysql:8.4<br/>:3307")]
        redis[("redis:7<br/>:6379")]
        mailpit["mailpit<br/>SMTP :1025 · UI :8025"]
    end
    serve --> mysql & redis & mailpit
    listen --> mysql & redis & mailpit
```

| Perintah | Fungsi |
|---|---|
| `make setup` | Dari `git clone` sampai 3 klinik contoh siap |
| `make dev` | Server + Vite + Horizon (restart otomatis saat kode berubah) |
| `php artisan tenants:migrate` | Migrasi semua tenant + sinkronisasi hak MySQL |
| `make test` | Seluruh suite |
| `make test-isolation` | Suite isolasi saja (gerbang CI) |
| `make db-users` | User MySQL pusat berhak terbatas (idempoten) |
| `make fresh` | Hapus semua tenant, migrasi & seed ulang |
| `make tenants` | Daftar tenant & alamatnya |
| `php artisan tenant:create <slug> "<nama>" <email> [--sync]` | Klinik baru |
| `php artisan tenant:delete <slug> [--force]` | Ekspor + hapus |
| `php artisan vendor:user <email> [--name=]` | Akun operator panel vendor / ganti password |
| `php artisan satusehat:prune-archives [--days=]` | Pangkas arsip payload SATUSEHAT di semua klinik (terjadwal harian) |
| `php artisan satusehat:retry-ihs [--tenant=] [--sync]` | Cari ulang IHS pasien tertunda (terjadwal tiap jam; `--sync` tanpa worker) |

Port MySQL digeser ke **3307** agar tidak bentrok dengan MySQL/MariaDB XAMPP.

Variabel lingkungan penting (lihat `.env.example`):

| Variabel | Dev | Test |
|---|---|---|
| `CENTRAL_DOMAIN` | `simklinik.localhost` | `simklinik.test` |
| `DB_USERNAME` / `DB_PASSWORD` (pusat, terbatas) | `simklinik` / `simklinik-lokal` | sama |
| `TENANCY_ADMIN_DB_USERNAME` / `_PASSWORD` | `root` / `secret` | sama |
| `TENANCY_DB_PREFIX` | `simklinik_` | `simklinik_test_` |
| `TENANCY_DB_USER_PREFIX` | `sk_` | `skt_` |
| `SESSION_DRIVER` / `CACHE_STORE` / `QUEUE_CONNECTION` | redis / redis / redis | redis (DB 15) / redis / sync |
| `SESSION_IDLE_TIMEOUT` | `15` | — |
| `MAIL_MAILER` | smtp → Mailpit | array |
| `REDIS_QUEUE_RETRY_AFTER` | `240` | bawaan config |
| `REDIS_QUEUE_CONNECTION` / `HORIZON_REDIS_CONNECTION` | `default` | `cache` (DB 15) |
| `VENDOR_DOMAIN` | bawaan `admin.<CENTRAL_DOMAIN>` | bawaan (`admin.simklinik.test`) |
| `VENDOR_IDLE_TIMEOUT` | `30` | bawaan |
| `AUDIT_ACCESS_DEDUP_SECONDS` | `60` | `60` |
| `SATUSEHAT_FAKE` / `SATUSEHAT_FAKE_DOWN` | `true` / `false` (sandbox sungguhan: `false`) | `false` — test memanggil `FakeSatusehat::register()` sendiri |
| `SATUSEHAT_LOCAL_ORGANIZATION_ID` / `_CLIENT_ID` / `_CLIENT_SECRET` | kosong; isi di `.env` asli untuk sandbox | kosong. Hanya dibaca `LocalSatusehatCredentialSeeder` (local) untuk Klinik Melati — runtime selalu dari database |
| `CLINIC_TIMEZONE` | `Asia/Makassar` | bawaan |

---

## 18. Peta kode

```
app/
├── Console/Commands/        CreateTenant, DeleteTenant, UpsertVendorUser (vendor:user),
│                            PruneSatusehatArchives
├── Enums/                   TenantStatus (aturan akses & transisi), AuditEvent, VendorActivity,
│                            SatusehatEnvironment, IdentityStatus, IhsPendingReason, Sex, ConsentMethod,
│                            QueueStatus (aturan transisi), QueuePriority
├── Events/                  TenantProvisioned, TenantProvisioningStepCompleted
├── Exceptions/              TenantProvisioningException, HardDeleteForbiddenException,
│                            TenantContextMismatchException, SatusehatException, InvalidNikException
├── Http/
│   ├── Controllers/Tenant/  Auth/*, UserController, AuditLogController, SatusehatSettingsController,
│   │                        RegistrationController, PatientController, QueueEntryController
│   ├── Controllers/Vendor/  Auth/AuthenticatedSessionController, TenantController
│   ├── Middleware/          EnsureTenantIsUsable, ScopeSessionToTenant,
│   │                        EnforceIdleTimeout, PreventAccessFromTenantDomains,
│   │                        HandleInertiaRequests, AssignRequestId, LogRecordAccess,
│   │                        ScopeSessionToCentral
│   └── Requests/            Auth/LoginRequest, Vendor/VendorLoginRequest
├── Jobs/                    TenantAwareJob ← induk job klinik
│                            SendUserInvitation, SendPasswordResetLink, RetryPendingIhs (tenant)
│                            ProvisionTenant, DeleteTenantDatabase (pusat)
├── Listeners/               AuditSecurityEvents (klinik), RecordVendorAuthActivity (vendor)
├── Models/                  Tenant, Domain, TenantSetting, VendorUser, VendorActivityLog,
│                            SatusehatCredential (pusat)
│                            User, Polyclinic, AuditLog, Patient, PatientConsent, QueueEntry,
│                            SatusehatPayloadArchive (tenant)
│                            ClinicalModel ← induk model klinis (S2)
│                            Concerns/Auditable, Builders/ClinicalBuilder
├── Notifications/           TenantAdminInvitation, ResetPasswordNotification
├── Policies/                UserPolicy
├── Providers/               TenancyServiceProvider  ← pusat semua kabel tenancy
│                            HorizonServiceProvider, AppServiceProvider
├── Rules/TenantSlug.php
├── Services/Tenancy/        TenantProvisioner, TenantExporter, TenantStatusChanger
└── Support/
    ├── Rbac/                PermissionCatalog, RoleAssignment
    ├── Satusehat/           SatusehatClient ← satu-satunya jalan ke SATUSEHAT,
    │                        SatusehatTokenProvider, SatusehatConnectionTester,
    │                        FakeSatusehat, OperationOutcome, SatusehatPatient, MaskedName
    ├── Patients/            Nik, MedicalRecordNumberGenerator, PatientRegistrar,
    │                        NikLookupReceipt, DuplicatePatientFinder, PatientSearch,
    │                        IhsMatcher, IhsRetrySchedule, IhsRetrier
    ├── Queue/               QueueTicketIssuer ← satu-satunya jalan menerbitkan nomor antrian
    │                        QueueCaller ← "panggil berikutnya" dengan kunci per poli
    ├── Sequence.php         penghitung atomik per klinik (nomor RM, nomor antrian)
    ├── Tenancy/             TenantDatabaseManager, TenantDatabaseConfig,
    │                        TenantDatabaseGrants, UuidV7Generator, TenantRegistrationRules
    ├── Audit/AuditLogger.php  satu-satunya jalan menulis jejak audit klinik
    ├── Audit/VendorActivityLogger.php  satu-satunya jalan menulis jejak vendor
    ├── QueueTimeoutGuard.php
    └── ForbiddenMessage.php

config/       tenancy.php, permission.php, auth.php (broker invitations), horizon.php,
              simklinik.php (idle timeout, database_grants, audit)
database/
├── migrations/              pusat
├── migrations/tenant/       tenant
└── seeders/                 DatabaseSeeder → operator lokal + TenantSeeder
                             + LocalSatusehatCredentialSeeder (pusat, lokal saja)
                             TenantDatabaseSeeder → RolesAndPermissions, Polyclinic (tenant)
routes/       tenant.php, vendor.php, central.php, console.php
docker/       mysql/central-user.sql (user MySQL pusat)
.github/      workflows/tests.yml (lint → isolasi → suite lengkap)
```

**Model mana hidup di mana:**

| Model | Koneksi | Cara |
|---|---|---|
| `Tenant`, `Domain` | pusat | trait `CentralConnection` dari paket |
| `TenantSetting`, `VendorUser`, `VendorActivityLog` | pusat | trait `CentralConnection` |
| `User`, `Polyclinic`, `AuditLog`, `Role`, `Permission` | tenant | koneksi default (ditukar bootstrapper) |

---

## 19. Catatan keputusan

Ringkas, dengan alasan. Keputusan yang sudah diambil tidak diperdebatkan ulang
tanpa informasi baru.

| # | Keputusan | Alasan | Alternatif yang ditolak |
|---|---|---|---|
| 1 | Database-per-tenant | Isolasi mudah dibuktikan saat audit; ekspor per klinik sederhana; blast radius kecil | Satu database + `tenant_id` — isolasi bergantung disiplin setiap query |
| 2 | User MySQL per tenant | Lapis isolasi yang tidak bisa dilanggar kode aplikasi | Satu user aplikasi untuk semua database |
| 3 | Identifikasi subdomain + pola domain di rute | Pemisahan terjadi saat pencocokan rute, tidak bergantung pada middleware yang bisa terlupa | Middleware saja; identifikasi lewat path |
| 4 | `db_host`/`db_port` disimpan sejak awal | Memindahkan tenant besar ke server lain cukup UPDATE satu baris | Menambahkannya "nanti kalau perlu" |
| 5 | Nama DB dari slug, PK UUID v7 | Terbaca saat troubleshooting; v7 berurutan untuk indeks InnoDB | Nama DB dari UUID; UUID v4 |
| 6 | Provisioning eksplisit dengan rollback, bukan event `TenantCreated` | Butuh urutan langkah yang jelas dan pembersihan saat gagal | Pipeline event bawaan paket |
| 7 | Ekspor wajib sebelum hapus | Retensi 25 tahun (Permenkes 24/2022) | Flag `--no-export` |
| 8 | `read_only` alih-alih blokir saat tunggakan | FR-M23.4 | Suspensi total |
| 9 | `clinic_admin` tanpa akses rekam medis | Minimisasi akses (UU PDP) | Admin = superuser |
| 10 | Tanpa "ingat saya", idle 15 menit | Komputer klinik dipakai bergantian | Sesi panjang |
| 11 | Undangan untuk admin pertama, bukan password sementara | Vendor tidak pernah tahu password admin klinik | Password dikirim via email |
| 12 | Test melawan MySQL/Redis sungguhan | Driver pengganti membuktikan hal yang salah | SQLite in-memory, driver `array` |
| 13 | `.localhost` untuk subdomain lokal | Tanpa setup DNS per mesin | dnsmasq, `/etc/hosts` |
| 14 | Hak MySQL per tabel + koneksi migrator terpisah | Satu-satunya cara membuat audit append-only dan larangan hard delete berlaku di level database; sekaligus mencabut DDL dari user runtime | `REVOKE` per tabel di atas grant level database (tidak didukung MySQL); trigger `BEFORE DELETE` (bisa di-`DROP` user yang sama, dan `TRUNCATE` melewatinya) |
| 15 | Jejak audit per tenant, bukan di pusat | Ikut terisolasi, terekspor, dan tidak terbaca vendor | Tabel audit global di database pusat |
| 16 | Akses baca dicatat per rekam medis yang dibuka + deduplikasi 60 detik | Menjawab pertanyaan sengketa tanpa membanjiri log | Mencatat setiap baris daftar; tanpa deduplikasi |
| 17 | `TenantAwareJob` memverifikasi, bukan memindahkan konteks | Model di properti job mungkin sudah di-restore dari database yang salah | Menginisialisasi ulang tenancy di `handle()` |
| 18 | Token dibuat di dalam worker | Payload terlihat di Horizon; vendor tidak boleh bisa mengambil alih akun klinik | Notifikasi ter-queue biasa yang membawa token |
| 19 | Horizon dijaga login vendor (sebelum S1-10: basic auth fail-closed) | Dashboard memuat identitas pengguna klinik; satu identitas operator untuk panel dan antrian, tercatat di jejak vendor | Gate bawaan Horizon (terbuka tanpa syarat di `local`); basic auth bersama tanpa jejak siapa yang masuk |
| 20 | Koneksi pusat berhak terbatas, admin server lewat `tenancy_admin` | Butir 7 S1-09 dan PRD §4.2 harus benar di level database, bukan konvensi | Satu user root untuk semua koneksi |
| 21 | Satu berkas isolasi, test dipindahkan bukan disalin | Satu sumber bukti; tidak ada dua versi yang menyimpang | Test isolasi tersebar per fitur |
| 22 | GitHub Actions dengan isolasi sebagai job gerbang | Remote repo di GitHub; suite lengkap tidak berarti di atas isolasi yang bocor | Satu job untuk semua test |
| 23 | Operator vendor di tabel pusat sendiri dengan guard `vendor` | Vendor adalah Prosesor (PRD §4.2): tidak punya akun di klinik, dan staf klinik tidak bisa masuk ke panel | Peran `super_admin` di tabel `users` tenant; satu tabel pengguna global |
| 24 | Pengikatan sesi pusat memakai kunci `_tenant_id` yang sama, bernilai `central` | Penolakan dua arah tanpa mengubah `ScopeSessionToTenant` | Kunci sesi terpisah per sisi (tiap middleware harus tahu kunci sisi lain) |
| 25 | Jejak vendor di pusat (`vendor_activity_logs`), bukan di jejak audit klinik | Tindakan vendor terjadi di registry pusat dan harus tetap ada walau klinik ditangguhkan atau dihapus | Menulis ke `audit_logs` setiap klinik yang disentuh |
| 26 | Landing page tanpa daftar klinik | Siapa saja klien vendor bukan informasi publik | Daftar sementara sejak S1-03 |
| 27 | Tidak ada server sampai sebelum data pasien sungguhan (S2-00) | Sandbox SATUSEHAT terjangkau dari laptop, ditolak di level autentikasi, bukan jaringan; panggilan hanya keluar | Membeli VPS staging sekarang; tunnel dari laptop |
| 28 | Kredensial SATUSEHAT di pusat, dienkripsi `APP_KEY` | Sama dengan `db_password`; kunci di environment, bukan di database (PRD §8.3); rotasi lewat `APP_PREVIOUS_KEYS` tanpa mematikan integrasi | Kunci enkripsi khusus SATUSEHAT (setup & CI bertambah tanpa manfaat keamanan nyata); kredensial di database klinik (worker & panel tak bisa melihat status koneksi) |
| 29 | Kunci token eksplisit + kedaluwarsa di dalam nilai | Tidak bergantung pada tag tenant atau jam Redis; satu token per kredensial per klinik | Cache facade dengan tag tenant; TTL Redis saja |
| 30 | Arsip payload di database klinik; pencarian NIK tanpa badan respons | Arsip menyangkut pasien (ikut isolasi & ekspor); sebelum disimpan dan disetujui, hasil pencarian tidak layak disimpan | Arsip global di pusat; arsip semua badan respons |
| 31 | Penghitung `INSERT … ON DUPLICATE KEY UPDATE LAST_INSERT_ID()` | Atomik dalam satu pernyataan, tanpa transaksi eksplisit, aman lintas proses | `MAX()+1`; `lockForUpdate` dalam transaksi (baris penghitung pertama tetap berebut) |
| 32 | NIK divalidasi strukturnya; selisih tanggal lahir = peringatan | NIK tidak punya checksum; data uji resmi pun tidak cocok | Menolak NIK yang tanggalnya tidak cocok |
| 33 | Zona waktu klinik terpisah dari `app.timezone` (UTC) | Penyimpanan UTC tetap konsisten; "hari ini" milik klinik, bisa berbeda per klinik | Mengubah `app.timezone` ke WITA |
| 34 | Rekam IHS dipilih dari `active` + identifier `ihs-number`; lebih dari satu = ambigu | Sandbox mengembalikan sampai 40 resource per NIK, urutan tidak dijamin, dan pernah dua rekam IHS aktif untuk satu NIK | Entri pertama; rekam terbaru menurut `meta.lastUpdated` |
| 35 | Hasil pencarian NIK dibawa browser sebagai kuitansi terenkripsi yang mengikat klinik + NIK | Simpan tidak boleh menunggu SATUSEHAT; tidak ada yang disimpan sebelum persetujuan; IHS tidak boleh berasal dari isian browser | Lookup di dalam request simpan; hasil di cache/sesi server; IHS dikirim ke browser lalu dikirim balik |
| 36 | Nama tersamar dicocokkan ketat (jumlah kata sama, awalan per kata) | Salah pasang IHS = rekam medis terkirim atas nama orang lain; tertunda hanya berarti ditinjau | Cocok sebagian kata; petugas boleh memaksa pasang IHS |
| 37 | Nomor antrian dari `Sequence` per poli per tanggal klinik, bukan `lockForUpdate` pada baris penghitung | Sama dengan nomor RM (keputusan #31): satu pernyataan atomik, sudah teruji paralel; baris penghitung hari baru belum ada untuk dikunci | `lockForUpdate` seperti rencana awal S2-06; `MAX(number)+1`; job reset tengah malam |
| 38 | "Panggil berikutnya" mengunci baris poli sebagai mutex, lalu kandidat dengan `FOR UPDATE` | Urutan panggil memakai `ORDER BY CASE` (filesort); InnoDB mengunci semua baris yang dipindai, jadi dengan `SKIP LOCKED` pemanggil kedua melewati semuanya dan keliru melihat antrian kosong | `FOR UPDATE SKIP LOCKED` pada antrian; kolom rank tersimpan + indeks; Redis lock |
| 39 | Prioritas antrian mutlak; saran lansia per klinik, bawaan aktif | Paling sederhana untuk dijelaskan di ruang tunggu; SATUSEHAT tidak mengatur antrian. Selang-seling menunggu permintaan klinik pilot | Selang-seling 1:2; usia ≥ 60 otomatis berprioritas |
| 41 | Display ruang tunggu lewat token di URL (hash di database), bukan akun TV | TV murah cukup dibuka dari bookmark; tidak ada sesi staf yang bisa dipakai membuka rekam medis dari TV; pencabutan seketika | Akun "display" dengan password; token sekali pakai ditukar cookie; layar petugas diputar ke ruang tunggu |
| 40 | Jadwal retry IHS diturunkan dari `ihs_attempts` + `ihs_checked_at`; gangguan tingkat klinik tidak menghitung percobaan | Tanpa kolom/migrasi baru; amandemen NIK otomatis memulai ulang jadwal. Batas 14 hari tidak boleh habis karena SATUSEHAT mati | Kolom `ihs_next_attempt_at`; job per pasien; setiap kegagalan = satu percobaan |

---

## 20. Belum dibangun & utang yang diketahui

### Sisa Sprint 1

| Task | Dampak ke arsitektur |
|---|---|
| **S1-11** Staging | Nginx + PHP-FPM, wildcard TLS via DNS-01, supervisor worker |

### Utang teknis & risiko terbuka

- **Arsip ekspor belum terenkripsi.** Wajib selesai sebelum ada tenant nyata.
- **Ekspor memuat tabel ke memori** (`cursor()` dengan PDO buffered). Aman untuk
  tenant baru, perlu streaming untuk tenant besar.
- **Belum ada 2FA** untuk `clinic_admin` (FR-M21.5).
- **Belum ada wajib ganti password** untuk akun yang password awalnya dibuat
  admin.
- **Penonaktifan akun** (FR-M21.7) baru ada policy-nya; UI dan pencabutan sesi
  belum.
- **Timer idle di klien belum diuji otomatis** — belum ada infrastruktur test JS.
- **Batas koneksi MySQL** (`max_connections=500` di dev) belum dihitung terhadap
  `pm.max_children` produksi (PRD §5.4 poin 5).
- **Pola penyamaran nama SATUSEHAT belum dipastikan** dari dokumentasi resmi;
  `MaskedName` mengikuti pola yang terlihat di sandbox. Kalau pola produksi
  berbeda, akibatnya pasien tertunda (`name_mismatch`), bukan salah pasang IHS.
- **Teks persetujuan bawaan masih draf** (`simklinik.patient_consent`), belum
  ditinjau ahli hukum — termasuk apakah pelaporan SATUSEHAT berdasar
  persetujuan atau kewajiban hukum. Wajib sebelum data pasien sungguhan. Belum
  ada UI untuk teks persetujuan per klinik (hanya `tenant_settings`).
- **Ambang kemiripan duplikat** (85% nama, 80% nama ibu) belum diuji dengan data
  pendaftaran sungguhan.
- **AC M1 (NIK → nomor antrian < 20 detik pasien lama, < 60 detik pasien baru)
  belum diukur** dengan petugas sungguhan; alurnya utuh sejak S2-06.
- **Suara display belum diuji di TV/Android sungguhan.** Ketersediaan suara
  `id-ID` berbeda per perangkat; chime adalah cadangannya. Logika pengumuman di
  browser belum punya test otomatis (belum ada infrastruktur test JS).
- **Token display ada di URL**, jadi akan tercatat di access log web server
  produksi. Atur Nginx agar tidak mencatat path `/display/` (atau
  menyamarkannya) saat S1-11.
- **Antrian yang tertinggal kemarin** (masih menunggu/dipanggil/dilayani saat
  hari berganti) tidak ditutup otomatis. Layar hanya menampilkan hari ini, jadi
  tidak mengganggu, tetapi laporan kunjungan kelak perlu aturan penutupnya.
- **Scheduler belum berjalan di mana pun** selain `schedule:work` lokal —
  staging (S1-11) belum ada. Di produksi butuh cron `schedule:run` tiap menit.
- **Belum ada UI pengaturan antrian** — `queue.suggest_elderly_priority` baru
  bisa diubah lewat `tenant_settings`.
- **Polling**: layar petugas 20 request/menit, display 30 request/menit per
  layar. Klinik pratama dengan 2 TV + 3 layar petugas ≈ 120 request/menit —
  ringan, tetapi masuk hitungan `pm.max_children` saat S1-11.
- **Pemilih environment SATUSEHAT** (staging/production, FR-M0.5) baru ada di
  model (`tenant_settings.satusehat.environment`), belum di UI. Sengaja: production
  baru relevan di paket Pra-Pilot.
- **Master wilayah Kemendagri** belum ada; NIK divalidasi sampai provinsi.
- **Jejak vendor belum append-only di level MySQL.** `vendor_activity_logs`
  hanya menolak update/delete di model; user MySQL pusat masih berhak penuh atas
  database pusat. Perlu user/grant per tabel seperti `audit_logs` klinik.
- **Belum ada 2FA untuk operator vendor**, padahal panel bisa menangguhkan klinik.
  Wajib sebelum ada klinik nyata.
- **Panel vendor belum punya:** penghapusan klinik (masih `tenant:delete`),
  dashboard kesehatan tenant (FR-M23.2), langganan (FR-M23.3), dan paginasi
  daftar klinik.
- **Jejak audit belum tahan terhadap admin MySQL.** Hak per tabel menahan
  aplikasi, tetapi root database masih bisa mengubah baris. Rencana: rantai hash
  (setiap baris memuat hash baris sebelumnya) supaya perubahan terdeteksi.
- **Pertumbuhan `audit_logs`** di bawah retensi 25 tahun (FR-M22.5) belum punya
  strategi partisi atau arsip.
- **Perubahan permission pada peran** belum diaudit (event
  `PermissionAttached` sengaja belum didengarkan: seeder memicunya ratusan kali).
  Wajib sebelum ada UI pengaturan peran.
- **Laporan audit siap cetak** (FR-M22.9) dan ekspornya belum ada.
- **Kredensial `tenancy_admin`** berada di environment yang sama dengan proses
  web. Staging/produksi (S1-11) sebaiknya memisahkan environment web dari worker
  provisioning, dan tenant yang dipindah ke server DB lain butuh akun admin
  server itu.
- **Berkas tenant tidak ikut `tenant:delete`.** Ekspor hanya berisi database, dan
  direktori `storage/tenant<id>` tertinggal setelah tenant dihapus. Belum ada
  fitur unggah, tetapi wajib beres sebelum ada.
- **`tenants:migrate` berhenti di tenant pertama yang gagal**; tenant sesudahnya
  tertinggal sampai dijalankan ulang. Skrip deploy (S1-11) harus menghentikan
  rilis pada kode keluar bukan nol.
- **Notifikasi job gagal** ke operator (Horizon) belum dikonfigurasi.
