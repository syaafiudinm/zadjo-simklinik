<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use App\Enums\SatusehatEnvironment;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * SATUSEHAT tiruan, untuk test dan untuk `make dev` tanpa kredensial sandbox
 * (`SATUSEHAT_FAKE=true`).
 *
 * Bentuk respons mengikuti yang TEREKAM dari sandbox dan dokumentasi resmi
 * (docs/satusehat-sandbox.md), bukan karangan. Kalau API sungguhan ternyata
 * berbeda, perbarui catatan itu dan kelas ini di commit yang sama.
 *
 * Aturan tiruan:
 *  - Client Secret yang memuat kata "salah" ditolak (401), selain itu diterima;
 *  - Organization ID berawalan "tidak-ada" → 404;
 *  - Patient by NIK: sepuluh pasien uji resmi sandbox ditemukan, NIK lain tidak;
 *  - mode `down()` (atau `SATUSEHAT_FAKE_DOWN=true`) → semua koneksi gagal.
 *
 * Hanya host SATUSEHAT yang ditiru; permintaan HTTP lain tetap berjalan.
 */
final class FakeSatusehat
{
    /**
     * Pasien uji resmi sandbox (dokumentasi Patient, "Daftar Data Pasien untuk
     * Proses Uji Coba/Sandbox(Staging)"). Data uji publik, bukan orang sungguhan.
     *
     * @var array<string, array{name: string, ihs: string}>
     */
    public const SANDBOX_PATIENTS = [
        '9271060312000001' => ['name' => 'Ardianto Putra', 'ihs' => 'P02478375538'],
        '9204014804000002' => ['name' => 'Claudia Sintia', 'ihs' => 'P03647103112'],
        '9104224509000003' => ['name' => 'Elizabeth Dior', 'ihs' => 'P00805884304'],
        '9104223107000004' => ['name' => 'Dr. Alan Bagus Prasetya', 'ihs' => 'P00912894463'],
        '9104224606000005' => ['name' => 'Ghina Assyifa', 'ihs' => 'P01654557057'],
        '9104025209000006' => ['name' => 'Salsabilla Anjani Rizki', 'ihs' => 'P02280547535'],
        '9201076001000007' => ['name' => 'Theodore Elisjah', 'ihs' => 'P01836748436'],
        '9201394901000008' => ['name' => 'Sonia Herdianti', 'ihs' => 'P00883356749'],
        '9201076407000009' => ['name' => 'Nancy Wang', 'ihs' => 'P01058967035'],
        '9210060207000010' => ['name' => 'Syarif Muhammad', 'ihs' => 'P02428473601'],
    ];

    private static bool $down = false;

    public static function register(bool $down = false): void
    {
        self::$down = $down;

        $stubs = [];
        foreach (SatusehatEnvironment::cases() as $environment) {
            foreach ([$environment->oauthUrl(), $environment->fhirUrl()] as $url) {
                $stubs[parse_url($url, PHP_URL_HOST).'/*'] = fn (Request $request) => self::respond($request);
            }
        }

        Http::fake($stubs);
    }

    /** Semua permintaan ke SATUSEHAT gagal di level koneksi. */
    public static function down(): void
    {
        self::$down = true;
    }

    public static function up(): void
    {
        self::$down = false;
    }

    /** Token tiruan diturunkan dari client_id, supaya test bisa tahu milik siapa sebuah token. */
    public static function tokenFor(string $clientId): string
    {
        return 'fake-'.substr(hash('sha256', $clientId), 0, 32);
    }

    private static function respond(Request $request): PromiseInterface|Response
    {
        if (self::$down) {
            return (Http::failedConnection('SATUSEHAT tiruan sedang dimatikan.'))($request);
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (str_ends_with($path, '/accesstoken')) {
            return self::token($request);
        }

        if (! str_starts_with($request->header('Authorization')[0] ?? '', 'Bearer fake-')) {
            return self::outcome(401, 'error', 'invalid-access-token', 'Invalid Access Token.');
        }

        if (preg_match('#/Organization/([^/?]+)$#', $path, $match)) {
            return str_starts_with(rawurldecode($match[1]), 'tidak-ada')
                ? self::outcome(404, 'error', 'not-found', 'Resource Organization not found')
                : Http::response(['resourceType' => 'Organization', 'id' => rawurldecode($match[1]), 'name' => 'Organisasi Uji (tiruan)', 'active' => true]);
        }

        if (str_ends_with($path, '/Patient')) {
            return self::patientSearch($request);
        }

        return self::outcome(404, 'error', 'not-found', 'Not found');
    }

    private static function token(Request $request): PromiseInterface
    {
        $data = $request->data();

        if (str_contains((string) ($data['client_secret'] ?? ''), 'salah') || ($data['client_id'] ?? '') === '') {
            return self::outcome(401, 'invalid', 'value', 'The user or system was not able to be authenticated (either client_id or client_secret combination is unacceptable)');
        }

        return Http::response([
            'refresh_token_expires_in' => '0',
            'api_product_list' => '[api-sandbox]',
            'organization_name' => 'ihs-sandbox',
            'token_type' => 'BearerToken',
            'issued_at' => (string) (now()->getTimestamp() * 1000),
            'client_id' => $data['client_id'],
            'access_token' => self::tokenFor((string) $data['client_id']),
            // Sandbox sungguhan: ±4 jam (dokumentasi mencontohkan "3599").
            'expires_in' => '14399',
            'refresh_count' => '0',
            'status' => 'approved',
        ]);
    }

    private static function patientSearch(Request $request): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $identifier = (string) ($query['identifier'] ?? '');
        $nik = str_starts_with($identifier, SatusehatClient::NIK_SYSTEM.'|')
            ? substr($identifier, strlen(SatusehatClient::NIK_SYSTEM) + 1)
            : null;
        $patient = $nik !== null ? (self::SANDBOX_PATIENTS[$nik] ?? null) : null;

        if ($patient === null) {
            return Http::response(['resourceType' => 'Bundle', 'type' => 'searchset', 'total' => 0, 'entry' => []]);
        }

        // Seperti sandbox sungguhan: nama disamarkan, dan satu NIK juga
        // mengembalikan resource Patient lain (id UUID, `active` kosong, tanpa
        // identifier IHS) — sengaja DITARUH DI DEPAN, supaya kode yang
        // mengambil "entri pertama" ketahuan di test.
        $masked = self::mask($patient['name']);
        $nikIdentifier = ['system' => SatusehatClient::NIK_SYSTEM, 'use' => 'official', 'value' => '################'];

        return Http::response([
            'resourceType' => 'Bundle',
            'type' => 'searchset',
            'total' => 2,
            'entry' => [
                [
                    'fullUrl' => 'Patient/0b6c2f6e-0000-4000-8000-'.substr($patient['ihs'], 1),
                    'resource' => [
                        'resourceType' => 'Patient',
                        'id' => '0b6c2f6e-0000-4000-8000-'.substr($patient['ihs'], 1),
                        'identifier' => [$nikIdentifier],
                        'name' => [['text' => $masked, 'use' => 'official']],
                        'meta' => ['lastUpdated' => '2025-11-25T08:31:09+00:00', 'versionId' => '1'],
                    ],
                ],
                [
                    'fullUrl' => 'Patient/'.$patient['ihs'],
                    'resource' => [
                        'resourceType' => 'Patient',
                        'id' => $patient['ihs'],
                        'active' => true,
                        'identifier' => [
                            $nikIdentifier,
                            ['system' => SatusehatClient::IHS_SYSTEM, 'use' => 'official', 'value' => $patient['ihs']],
                        ],
                        'name' => [['text' => $masked, 'use' => 'official']],
                        'meta' => ['lastUpdated' => '2026-12-03T03:01:20+00:00', 'versionId' => '1'],
                    ],
                ],
            ],
        ]);
    }

    /** "Ardianto Putra" → "Ar** Pu**", seperti yang dikirim sandbox. */
    public static function mask(string $name): string
    {
        return implode(' ', array_map(fn (string $word) => mb_substr($word, 0, 2).'**', preg_split('/\s+/', trim($name)) ?: []));
    }

    private static function outcome(int $status, string $severity, string $code, string $text): PromiseInterface
    {
        return Http::response([
            'resourceType' => 'OperationOutcome',
            'issue' => [['severity' => $severity, 'code' => $code, 'details' => ['text' => $text]]],
        ], $status);
    }
}
