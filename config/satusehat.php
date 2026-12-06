<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SATUSEHAT
|--------------------------------------------------------------------------
|
| Endpoint dan perilaku klien SATUSEHAT. Kredensial TIDAK di sini — setiap
| klinik punya kredensialnya sendiri, tersimpan terenkripsi di tabel pusat
| `satusehat_credentials` (FR-M0.1). Catatan integrasi: docs/satusehat-sandbox.md.
|
*/

return [
    /*
    | Environment untuk klinik yang belum memilih (FR-M0.5). Production baru
    | dipakai setelah klinik berstatus Terdaftar dan paket Pra-Pilot selesai.
    */
    'default_environment' => 'staging',

    'environments' => [
        'staging' => [
            'oauth_url' => env('SATUSEHAT_STAGING_OAUTH_URL', 'https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1'),
            'fhir_url' => env('SATUSEHAT_STAGING_FHIR_URL', 'https://api-satusehat-stg.dto.kemkes.go.id/fhir-r4/v1'),
        ],
        'production' => [
            'oauth_url' => env('SATUSEHAT_PRODUCTION_OAUTH_URL', 'https://api-satusehat.kemkes.go.id/oauth2/v1'),
            'fhir_url' => env('SATUSEHAT_PRODUCTION_FHIR_URL', 'https://api-satusehat.kemkes.go.id/fhir-r4/v1'),
        ],
    ],

    /*
    | Mode tiruan untuk pengembangan lokal tanpa kredensial sandbox. Semua
    | permintaan ke host SATUSEHAT dijawab App\Support\Satusehat\FakeSatusehat.
    | Tidak pernah aktif di produksi (lihat AppServiceProvider).
    */
    'fake' => (bool) env('SATUSEHAT_FAKE', false),

    // Tiruan yang "mati": semua koneksi gagal. Untuk memperagakan pendaftaran
    // saat SATUSEHAT tidak terjangkau (skrip demo Sprint 2 langkah 4).
    'fake_down' => (bool) env('SATUSEHAT_FAKE_DOWN', false),

    /*
    | Batas waktu dalam detik, per profil pemanggilan.
    |
    | interactive — dipanggil saat petugas menunggu di layar (lookup NIK).
    |               Tanpa retry: lebih baik cepat gagal dan pasien tetap
    |               terdaftar sebagai `ihs_pending` (AC M1).
    | background  — dipanggil dari job antrian. Retry eksponensial untuk
    |               5xx dan gangguan jaringan, tidak untuk 4xx.
    */
    'profiles' => [
        'interactive' => ['connect_timeout' => 2, 'timeout' => 3, 'retries' => 0],
        'background' => ['connect_timeout' => 3, 'timeout' => 10, 'retries' => 2],
    ],

    'token' => [
        // Token diperbarui sebelum benar-benar kedaluwarsa.
        'expiry_margin_seconds' => 120,

        // SATUSEHAT hanya mengizinkan satu percobaan per menit setelah
        // percobaan token gagal. Kegagalan di-cache selama ini supaya retry
        // otomatis tidak terus memperpanjang blokir.
        'failure_backoff_seconds' => 60,
    ],

    /*
    | Kredensial sandbox untuk pengembangan lokal. HANYA dibaca
    | LocalSatusehatCredentialSeeder di APP_ENV=local, untuk mengisi Klinik
    | Melati setelah `make fresh`. Aplikasi sendiri tidak pernah membacanya —
    | kredensial runtime selalu per klinik, dari database.
    */
    'local_credentials' => [
        'organization_id' => env('SATUSEHAT_LOCAL_ORGANIZATION_ID'),
        'client_id' => env('SATUSEHAT_LOCAL_CLIENT_ID'),
        'client_secret' => env('SATUSEHAT_LOCAL_CLIENT_SECRET'),
    ],

    // Arsip payload per klinik (PRD §5.3).
    'archive_retention_days' => (int) env('SATUSEHAT_ARCHIVE_RETENTION_DAYS', 90),

    /*
    | Pencarian ulang IHS terjadwal (S2-08). Jeda sebelum percobaan berikutnya,
    | menurut percobaan ke berapa yang terakhir; nilai terakhir berlaku untuk
    | seterusnya (harian). Berhenti kalau percobaan berikutnya jatuh lewat
    | `give_up_after_days` sejak percobaan pertama — pasien lalu tampil di
    | daftar "perlu tindakan".
    |
    | `per_run`: batas pencarian per klinik per jalan (scheduler tiap jam).
    | Kuota SATUSEHAT dipakai bersama; satu klinik dengan ratusan pasien
    | tertunda tidak boleh menghabiskannya.
    */
    'ihs_retry' => [
        'delays_minutes' => [60, 360, 1440],
        'give_up_after_days' => 14,
        'per_run' => (int) env('SATUSEHAT_IHS_RETRY_PER_RUN', 25),
        // Anggaran waktu satu jalan. Job antrian `default` di-timeout 60 detik;
        // satu panggilan profil `background` yang lambat bisa makan ±35 detik
        // (3 percobaan × 10 detik), jadi tidak ada panggilan baru setelah ini.
        'max_seconds' => 20,
    ],
];
