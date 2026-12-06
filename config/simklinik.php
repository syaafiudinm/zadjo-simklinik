<?php

declare(strict_types=1);

return [
    /*
    | Auto-logout setelah idle (FR-M21.6), dalam menit. Nilai bawaan untuk
    | semua klinik; tiap klinik bisa menimpanya lewat tenant_settings dengan
    | kunci `session.idle_timeout_minutes`.
    */
    'idle_timeout_minutes' => (int) env('SESSION_IDLE_TIMEOUT', 15),

    /*
    | Batas bawah dan atas yang boleh dipilih klinik. Batas atas mencegah
    | klinik mematikan fitur ini dengan angka raksasa; komputer di meja
    | pendaftaran sering ditinggal dalam keadaan login.
    */
    'idle_timeout_bounds' => [5, 120],

    /*
    | Zona waktu jam dinding klinik, bawaan untuk klinik yang belum mengaturnya
    | (`tenant_settings.clinic.timezone`). Aplikasi menyimpan waktu dalam UTC
    | (config/app.php); zona ini hanya menentukan batas "hari ini" untuk nomor
    | antrian dan "tahun ini" untuk nomor rekam medis.
    */
    'clinic_timezone' => env('CLINIC_TIMEZONE', 'Asia/Makassar'),

    /*
    | Teks persetujuan pemrosesan data pasien (FR-M1.8), bawaan untuk klinik
    | yang belum menulis teksnya sendiri (`tenant_settings.patient.consent`,
    | berbentuk {version, text}). `{klinik}` diganti nama klinik.
    |
    | Setiap persetujuan mencatat VERSI teks yang disetujui. Mengubah isi teks
    | wajib disertai versi baru, supaya selalu bisa dijawab "pasien ini
    | menyetujui kalimat yang mana".
    |
    | DRAF. Belum ditinjau ahli hukum; wajib ditinjau sebelum data pasien
    | sungguhan (paket Pra-Pilot, Sprint 2 §10).
    */
    'patient_consent' => [
        'version' => 'bawaan-2026-12',
        'text' => 'Saya menyetujui {klinik} mengumpulkan dan memproses data pribadi dan data kesehatan saya '
            .'untuk keperluan pelayanan kesehatan, termasuk pencatatan rekam medis elektronik dan pelaporan '
            .'ke platform SATUSEHAT Kementerian Kesehatan sesuai peraturan perundang-undangan. Data saya '
            .'dijaga kerahasiaannya dan hanya dapat diakses oleh tenaga kesehatan dan petugas yang berwenang. '
            .'Saya berhak mengakses dan meminta koreksi atas data saya.',
    ],

    'vendor' => [
        /*
        | Host panel vendor dan dashboard Horizon. Harus subdomain yang dipesan
        | (`tenancy.reserved_subdomains`) dan terdaftar di CENTRAL_DOMAINS,
        | supaya tidak pernah dicocokkan sebagai klinik.
        */
        'domain' => env('VENDOR_DOMAIN', 'admin.'.env('CENTRAL_DOMAIN', 'simklinik.localhost')),

        // Batas idle operator vendor, dalam menit. Panel ini bisa
        // menangguhkan klinik; sesi yang ditinggal terbuka sama berbahayanya
        // dengan meja pendaftaran.
        'idle_timeout_minutes' => (int) env('VENDOR_IDLE_TIMEOUT', 30),
    ],

    /*
    | Hak user MySQL runtime tenant, per tabel (lihat TenantDatabaseGrants).
    |
    | User runtime tidak pernah memegang hak DDL. Tabel yang tidak disebut
    | mendapat `default`. Tabel klinis yang dibangun di Sprint 2 WAJIB didaftarkan
    | tanpa DELETE — hard delete data klinis dilarang (FR-M22.4), dan larangan
    | itu harus berlaku juga untuk query yang melewati Eloquent.
    */
    'database_grants' => [
        'default' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'tables' => [
            // Append-only (FR-M22.3). Tidak bisa diubah atau dihapus dari
            // dalam aplikasi, oleh siapa pun, termasuk lewat tinker.
            'audit_logs' => ['SELECT', 'INSERT'],
            // Riwayat migrasi hanya ditulis koneksi migrator.
            'migrations' => ['SELECT'],
            // Arsip panggilan SATUSEHAT: tidak pernah diubah. DELETE hanya
            // untuk pemangkasan retensi 90 hari — ini log transport, bukan
            // rekam medis (S2-02).
            'satusehat_payload_archives' => ['SELECT', 'INSERT', 'DELETE'],

            // Data klinis — tanpa DELETE (FR-M22.4).
            'patients' => ['SELECT', 'INSERT', 'UPDATE'],
            // Persetujuan pasien: append-only (FR-M1.8).
            'patient_consents' => ['SELECT', 'INSERT'],
            // Antrian adalah riwayat kunjungan: nomor yang batal tetap
            // tercatat, tidak pernah dihapus (S2-06).
            'queue_entries' => ['SELECT', 'INSERT', 'UPDATE'],
            // Token display ruang tunggu: dicabut, tidak dihapus (S2-09).
            'queue_displays' => ['SELECT', 'INSERT', 'UPDATE'],
            // Penghitung nomor RM & antrian: tidak pernah dihapus, supaya
            // nomor yang sudah terbit tidak terbit ulang.
            'sequences' => ['SELECT', 'INSERT', 'UPDATE'],
        ],
    ],

    'audit' => [
        /*
        | Akses baca rekam medis yang sama oleh orang yang sama dalam jendela
        | ini dicatat sekali. Mencegah satu halaman yang di-refresh atau
        | di-prefetch menulis puluhan baris, tanpa kehilangan fakta aksesnya.
        */
        'access_dedup_seconds' => (int) env('AUDIT_ACCESS_DEDUP_SECONDS', 60),

        // Nilai kolom-kolom ini tidak pernah ditulis ke log audit.
        'masked_attributes' => ['password', 'remember_token', 'db_password', 'token', 'client_secret'],

        // Panjang minimum alasan amandemen data klinis (FR-M22.4).
        'amendment_reason_min_length' => 10,
    ],
];
