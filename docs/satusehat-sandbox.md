# SATUSEHAT — catatan integrasi sandbox (S2-00)

> Hasil spike S2-00, 4 Desember 2026. **Tidak memuat kredensial apa pun** —
> repo ini publik. Kredensial hanya diisi lewat halaman Pengaturan → SATUSEHAT
> di aplikasi klinik (tersimpan terenkripsi di database pusat).
>
> Dokumentasi SATUSEHAT diperbarui berkala. Kalau perilaku API berbeda dari
> catatan ini, yang benar adalah API — perbarui catatan ini dan `FakeSatusehat`
> di commit yang sama.

## Status

| Pertanyaan | Jawaban | Bukti |
|---|---|---|
| Apakah laptop dev bisa menjangkau sandbox? | **Ya** | `POST …/oauth2/v1/accesstoken` dari laptop dijawab `401 OperationOutcome` (kredensial ditolak), bukan ditolak jaringan |
| Apakah ada whitelist IP? | **Tidak** | Kredensial sandbox asli dipakai dari laptop dev (4 Des 2026): token terbit, `Organization` dan `Patient` terbaca |
| Kredensial sandbox sudah ada? | **Ya** (4 Des 2026) | Uji koneksi dari aplikasi berhasil tanpa mode tiruan |

Kesimpulan untuk ARCHITECTURE/Sprint 2 §2: **tidak perlu server** untuk integrasi sandbox.

## Mendapatkan kredensial sandbox

Menurut halaman *Akses Kode API Sandbox*:

1. Buka `https://satusehat.kemkes.go.id/platform` → **Daftar Sekarang**, lalu **Masuk**
2. Di Beranda, ubah toggle environment (kiri atas) ke **Sandbox**
3. Sidebar → **Kode Akses API** → terlihat *Organization ID*, *Client ID*, *Client Secret* untuk Sandbox (Staging)
4. **Ubah Data** → pilih *Tipe Kode Akses API* sesuai jenis institusi → **Simpan** (menentukan resource yang boleh diakses)

Halaman token menyebut kredensial diperoleh "setelah melakukan pengajuan via
email", jadi alur persetujuannya bisa saja butuh waktu. Kredensial
**production** baru muncul setelah institusi berstatus *Terdaftar* — urusan
paket Pra-Pilot, bukan Sprint 2.

## Memakai sandbox sungguhan di lokal

1. Di `.env` asli (bukan `.env.example` — repo publik):
   ```dotenv
   SATUSEHAT_FAKE=false
   SATUSEHAT_LOCAL_ORGANIZATION_ID=<Organization ID sandbox>
   SATUSEHAT_LOCAL_CLIENT_ID=<Client ID sandbox>
   SATUSEHAT_LOCAL_CLIENT_SECRET=<Client Secret sandbox>
   ```
2. `php artisan config:clear && php artisan db:seed` — mengisi kredensial Klinik
   Melati (staging). Klinik lain diisi lewat Pengaturan → SATUSEHAT.
3. Restart `make dev` (worker membaca konfigurasi saat start).
4. Login `admin@klinik-melati.test` → **SATUSEHAT** → **Uji koneksi**.

Pengingat rate limit: kalau uji koneksi gagal karena kredensial, tunggu satu
menit sebelum mencoba lagi — percobaan lebih cepat ditahan aplikasi, dan kalau
lolos ke SATUSEHAT akan diblokir di sana.

Kembali ke tiruan: `SATUSEHAT_FAKE=true`, `config:clear`, restart `make dev`.
Kredensial Klinik Melati yang tersimpan tetap ada dan tetap dipakai tiruan.

## Endpoint

| | Staging (sandbox) | Production |
|---|---|---|
| OAuth | `https://api-satusehat-stg.dto.kemkes.go.id/oauth2/v1` | `https://api-satusehat.kemkes.go.id/oauth2/v1` |
| FHIR R4 | `https://api-satusehat-stg.dto.kemkes.go.id/fhir-r4/v1` | `https://api-satusehat.kemkes.go.id/fhir-r4/v1` |

Keduanya ada di `config/satusehat.php`.

## Token

```
POST {oauth}/accesstoken?grant_type=client_credentials
Content-Type: application/x-www-form-urlencoded

client_id=…&client_secret=…
```

Respons sukses memuat antara lain `access_token`, `token_type` (`"BearerToken"`),
`issued_at` (epoch ms sebagai string), `expires_in`, `organization_name`,
`status`. **`expires_in` berupa string** — selalu di-cast ke integer.
Contoh dokumentasi `"3599"` (±1 jam), tetapi **sandbox sungguhan memberi ±4 jam**
(±14.400 detik, terukur 4 Des 2026). Kode membaca nilainya dari respons. Header permintaan berikutnya:
`Authorization: Bearer <access_token>`.

**Rate limit — penting untuk desain:**

- setelah satu percobaan gagal, kredensial itu hanya boleh mencoba lagi **1×/menit**;
- membuat token baru terlalu sering dalam 1 menit **diblokir**.

Akibatnya: token wajib di-cache sampai mendekati kedaluwarsa, kegagalan token
juga di-cache 60 detik (supaya retry otomatis tidak memperpanjang blokir), dan
tombol "Uji koneksi" menjelaskan kalau harus menunggu.

## Patient by NIK

```
GET {fhir}/Patient?identifier=https://fhir.kemkes.go.id/id/nik|<NIK>
```

Respons: `Bundle` `searchset` dengan `total` dan `entry[]` (`fullUrl`, `resource`).
**Terverifikasi di sandbox (4 Des 2026):**

1. **Nama ikut disamarkan** (`"Ar** Pu**"`), bukan hanya NIK (`################`).
   Tidak ada `birthDate`, `gender`, maupun `address`. Praktis, pencarian NIK
   **hanya memberi nomor IHS**; semua identitas lain diisi petugas.
2. **Satu NIK bisa mengembalikan banyak resource Patient** — terukur 1, 2, 12,
   bahkan 40. Hanya satu yang merupakan rekam IHS: `id` berformat `P` + 11 digit,
   `active: true`, dan membawa identifier
   `https://fhir.kemkes.go.id/id/ihs-number`. Sisanya ber-`id` UUID, `active`
   kosong, dan hanya membawa identifier NIK (kemungkinan dibuat pengguna sandbox
   lain). **Jangan pernah mengambil "entri pertama".** Aturan di
   `SatusehatClient::searchPatientByNik()`:

   | Rekam IHS aktif | Hasil |
   |---|---|
   | 0 | tidak ditemukan → pasien `ihs_pending` |
   | 1 | dipakai |
   | lebih dari 1 | `SatusehatException::AMBIGUOUS` — tidak pernah dipilih salah satunya |

3. **Tidak ditemukan** = `Bundle` dengan `total: 0` dan `entry: []`, HTTP 200.
4. **Data sandbox bisa berubah** oleh pengguna lain: rekam IHS untuk NIK uji
   bisa berbeda dari tabel resmi (lihat di bawah). Konsekuensi untuk S2-04:
   nama tersamar dari SATUSEHAT **wajib dicocokkan** dengan nama yang diketik
   petugas sebelum IHS dipasang — kalau tidak cocok, pasien tetap `ihs_pending`.
   Pola penyamaran yang terlihat: awal setiap kata dipertahankan (1–2 huruf)
   lalu `**`; pencocokan harus berbasis awalan per kata, tidak peka huruf besar.

Waktu respons dari laptop dev: 350–530 ms per pencarian, jauh di bawah batas
interaktif 3 detik.

### Pasien uji resmi (hanya untuk sandbox)

Dari tabel *Daftar Data Pasien untuk Proses Uji Coba/Sandbox (Staging)* di
dokumentasi Patient. Dipakai juga oleh `FakeSatusehat`:

| NIK | Nama | Gender | Tgl lahir | IHS | Sandbox sungguhan, 4 Des 2026 |
|---|---|---|---|---|---|
| 9271060312000001 | Ardianto Putra | male | 1992-01-09 | P02478375538 | ✓ 2 resource, 1 rekam IHS, `Ar** Pu**` |
| 9204014804000002 | Claudia Sintia | female | 1989-11-03 | P03647103112 | ✓ 12 resource, 1 rekam IHS |
| 9104224509000003 | Elizabeth Dior | female | 1976-07-07 | P00805884304 | ✓ |
| 9104223107000004 | Dr. Alan Bagus Prasetya | male | 1977-09-03 | P00912894463 | ✓ `D** Al** Ba** Pr**` |
| 9104224606000005 | Ghina Assyifa | female | 2004-08-21 | P01654557057 | IHS sama, nama tersamar `Bl**` — berbeda |
| 9104025209000006 | Salsabilla Anjani Rizki | female | 2001-04-16 | P02280547535 | ✗ 40 resource, **tanpa** rekam IHS aktif → tidak ditemukan |
| 9201076001000007 | Theodore Elisjah | female | 1985-09-18 | P01836748436 | IHS sama, nama `TH** EL** PA** TE**` |
| 9201394901000008 | Sonia Herdianti | female | 1996-06-08 | P00883356749 | ✗ rekam IHS aktif **lain**: `P20395356373`, `CH** CH** YO** F**` |
| 9201076407000009 | Nancy Wang | female | 1955-10-10 | P01058967035 | ✓ |
| 9210060207000010 | Syarif Muhammad | male | 1988-11-02 | P02428473601 | ✗ **dua** rekam IHS aktif → ditolak sebagai ambigu |

> **Perhatikan:** tanggal lahir yang tercantum **tidak cocok** dengan tanggal
> yang tertanam di NIK-nya (mis. `927106 031200 0001` → 3 Des 2000, tercatat
> 9 Jan 1992). Ini data uji, tapi juga pengingat bahwa ketidakcocokan NIK vs
> tanggal lahir harus menjadi **peringatan**, bukan penolakan.

## Organization

```
GET {fhir}/Organization/{organization_id}
```

Dipakai "Uji koneksi" untuk memastikan Organization ID terbaca dengan token
kredensial itu. Contoh dokumentasi hanya memuat `resourceType` dan `id`.

## Format error

| Status | Bentuk |
|---|---|
| 4xx | `application/json`, `OperationOutcome` dengan `issue[].severity`, `issue[].code`, `issue[].details.text` |
| 401 token | `code: "value"`, teks *"…client_id or client_secret combination is unacceptable"* (terekam langsung dari sandbox) |
| 401 FHIR | `code: "invalid-access-token"`, teks *"Invalid Access Token."* (terekam langsung) |
| 5xx | `text/plain`, mis. `Gateway Timeout` |

## Daftar verifikasi

- [x] Bentuk respons NIK tidak ditemukan — `Bundle`, `total: 0`, `entry: []`
- [x] Pencarian NIK sungguhan **tidak** mengirim `birthDate`/`gender`/`address`, dan nama disamarkan
- [x] Umur token sebenarnya — ±4 jam
- [ ] Bentuk lengkap `Organization` (uji koneksi berhasil; isi lengkap belum diperiksa — dibutuhkan Sprint 3)
- [x] Tidak ada whitelist IP per kredensial
- [ ] Pola penyamaran nama secara pasti dari dokumentasi resmi. S2-04 memakai pola yang terlihat di sandbox (`MaskedName`, ketat); pola lain berakibat IHS tertunda, bukan salah pasang

## Sumber

- Token: `satusehat.kemkes.go.id/platform/docs/id/api-catalogue/authentication/apis/token/`
- Patient: `satusehat.kemkes.go.id/platform/docs/id/api-catalogue/onboardings/apis/patient/`
- Organization: `satusehat.kemkes.go.id/platform/docs/id/api-catalogue/onboardings/apis/organization/`
- Endpoint: `satusehat.kemkes.go.id/platform/docs/id/postman-workshop/endpoint-information/`
- Akses sandbox: `satusehat.kemkes.go.id/platform/docs/id/api-code/access-sandbox/`
