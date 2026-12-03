<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use App\Exceptions\SatusehatException;
use App\Models\SatusehatCredential;
use App\Models\SatusehatPayloadArchive;
use App\Models\Tenant;
use App\Support\Patients\Nik;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;

/**
 * Satu-satunya jalan ke SATUSEHAT.
 *
 * Setiap panggilan:
 *  - hanya berjalan di dalam konteks tenant PEMILIK kredensial — klien yang
 *    dibuat untuk klinik A lalu dipakai setelah tenancy berpindah ke klinik B
 *    berhenti sebelum mengirim apa pun;
 *  - punya batas waktu eksplisit per profil (`interactive` / `background`,
 *    config/satusehat.php) dan tidak pernah menahan layar petugas lebih lama;
 *  - di-retry hanya untuk gangguan jaringan dan 5xx, tidak untuk 4xx;
 *  - memperbarui token sekali saat dijawab 401;
 *  - tercatat di `satusehat_payload_archives` database klinik, tanpa header.
 */
final class SatusehatClient
{
    public const NIK_SYSTEM = 'https://fhir.kemkes.go.id/id/nik';

    public const IHS_SYSTEM = 'https://fhir.kemkes.go.id/id/ihs-number';

    private string $profile = 'background';

    public function __construct(
        private readonly SatusehatCredential $credential,
        private readonly SatusehatTokenProvider $tokens,
    ) {}

    /** Klien untuk klinik yang sedang aktif, dengan kredensial environment aktifnya. */
    public static function forCurrentTenant(): self
    {
        if (! tenancy()->initialized) {
            throw new LogicException('Klien SATUSEHAT hanya dapat dibuat di dalam konteks klinik.');
        }

        /** @var Tenant $tenant */
        $tenant = tenant();
        $credential = $tenant->satusehatCredential();

        if ($credential === null) {
            throw SatusehatException::notConfigured();
        }

        return new self($credential, app(SatusehatTokenProvider::class));
    }

    /** Profil untuk panggilan yang ditunggu petugas di layar: batas waktu pendek, tanpa retry. */
    public function interactive(): self
    {
        $clone = clone $this;
        $clone->profile = 'interactive';

        return $clone;
    }

    public function credential(): SatusehatCredential
    {
        return $this->credential;
    }

    /**
     * @return array<string, mixed>
     */
    public function read(string $resourceType, string $id, string $label): array
    {
        $response = $this->send('GET', $resourceType.'/'.rawurlencode($id), [], $resourceType, archiveResponse: true);

        if ($response->status() === 404) {
            throw SatusehatException::notFound($label, OperationOutcome::detail($response));
        }

        return (array) $response->json();
    }

    /**
     * FR-M1.2 — mencari pasien di SATUSEHAT berdasarkan NIK.
     *
     * Badan respons TIDAK diarsipkan: pada titik ini petugas belum menyimpan
     * apa pun dan pasien belum memberi persetujuan (FR-M1.8). Arsip hanya
     * mencatat bahwa pencarian terjadi, NIK tersamar, dan jumlah hasilnya.
     */
    public function searchPatientByNik(string $nik): ?SatusehatPatient
    {
        $identifier = self::NIK_SYSTEM.'|'.$nik;

        $response = $this->send(
            'GET',
            'Patient',
            ['identifier' => $identifier],
            'Patient',
            archiveResponse: false,
            archivedQuery: ['identifier' => self::NIK_SYSTEM.'|'.Nik::mask($nik)],
            summarize: fn (array $bundle) => [
                'total' => (int) ($bundle['total'] ?? count($bundle['entry'] ?? [])),
                'ihs_records' => count(self::ihsRecords($bundle)),
            ],
        );

        // Bukan "entri pertama": urutan hasil tidak dijamin, dan hanya satu
        // dari banyak resource Patient ber-NIK sama yang merupakan rekam IHS.
        $records = self::ihsRecords((array) $response->json());

        return match (count($records)) {
            0 => null,
            1 => SatusehatPatient::fromResource(reset($records)),
            default => throw SatusehatException::ambiguous(array_keys($records)),
        };
    }

    /**
     * Rekam IHS aktif dalam sebuah Bundle hasil pencarian, per nomor IHS.
     *
     * @param  array<string, mixed>  $bundle
     * @return array<string, array<string, mixed>>
     */
    private static function ihsRecords(array $bundle): array
    {
        $records = [];

        foreach ((array) ($bundle['entry'] ?? []) as $entry) {
            $resource = is_array($entry) ? ($entry['resource'] ?? null) : null;

            if (is_array($resource) && ($ihs = SatusehatPatient::ihsNumberOf($resource)) !== null) {
                $records[$ihs] = $resource;
            }
        }

        return $records;
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>|null  $archivedQuery  query yang dicatat di arsip, bila berbeda (data pribadi disamarkan)
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $summarize
     */
    private function send(
        string $method,
        string $path,
        array $query,
        ?string $resourceType,
        bool $archiveResponse,
        ?array $archivedQuery = null,
        ?callable $summarize = null,
    ): Response {
        $this->assertOwnerContext();

        $profile = config("satusehat.profiles.{$this->profile}");
        $url = $this->credential->environment->fhirUrl().'/'.$path;
        $started = hrtime(true);
        $attempts = 0;
        $refreshedToken = false;
        $response = null;
        $failure = null;

        try {
            while (true) {
                $attempts++;

                try {
                    $response = Http::withToken($this->tokens->token($this->credential))
                        ->acceptJson()
                        ->connectTimeout((int) $profile['connect_timeout'])
                        ->timeout((int) $profile['timeout'])
                        ->send($method, $url, ['query' => $query]);
                } catch (ConnectionException $e) {
                    if ($attempts <= (int) $profile['retries']) {
                        $this->backoff($attempts);

                        continue;
                    }

                    throw SatusehatException::unreachable($e);
                }

                // Token kedaluwarsa atau dicabut di sisi SATUSEHAT: minta yang
                // baru SEKALI. Lebih dari itu berarti kredensialnya yang salah.
                if ($response->status() === 401 && ! $refreshedToken) {
                    $refreshedToken = true;
                    $this->tokens->forget($this->credential);

                    continue;
                }

                if ($response->serverError() && $attempts <= (int) $profile['retries']) {
                    $this->backoff($attempts);

                    continue;
                }

                break;
            }

            if ($response->status() === 401) {
                $this->tokens->forget($this->credential);
                throw SatusehatException::invalidCredentials(OperationOutcome::detail($response));
            }

            if ($response->serverError()) {
                throw SatusehatException::unavailable($response->status(), OperationOutcome::detail($response));
            }

            if ($response->clientError() && $response->status() !== 404) {
                throw SatusehatException::rejected($response->status(), OperationOutcome::detail($response));
            }

            return $response;
        } catch (SatusehatException $e) {
            $failure = $e;

            throw $e;
        } finally {
            $this->archive(
                $method,
                $path,
                $archivedQuery ?? $query,
                $resourceType,
                $response,
                $failure,
                $attempts,
                (int) ((hrtime(true) - $started) / 1_000_000),
                $archiveResponse,
                $summarize,
            );
        }
    }

    /**
     * Klien dibuat untuk satu klinik dan hanya boleh berbicara atas nama klinik
     * itu, di konteks klinik itu. Arsip ditulis ke database klinik yang
     * sedang aktif — konteks yang salah berarti kredensial A dipakai lalu
     * jejaknya tertulis di database B.
     */
    private function assertOwnerContext(): void
    {
        $current = tenancy()->initialized ? tenant()->getTenantKey() : null;

        if ($current !== $this->credential->tenant_id) {
            throw new LogicException(sprintf(
                'Klien SATUSEHAT milik tenant [%s] dipakai di konteks [%s]. Dihentikan sebelum mengirim apa pun.',
                $this->credential->tenant_id,
                $current ?? 'pusat',
            ));
        }
    }

    private function backoff(int $attempt): void
    {
        usleep(250_000 * (2 ** ($attempt - 1)));
    }

    /**
     * @param  array<string, string>  $query
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $summarize
     */
    private function archive(
        string $method,
        string $path,
        array $query,
        ?string $resourceType,
        ?Response $response,
        ?SatusehatException $failure,
        int $attempts,
        int $durationMs,
        bool $archiveResponse,
        ?callable $summarize,
    ): void {
        $json = $response?->json();
        $json = is_array($json) ? $json : null;

        SatusehatPayloadArchive::create([
            'occurred_at' => now(),
            'environment' => $this->credential->environment->value,
            'method' => $method,
            'resource_type' => $resourceType,
            'url' => Str::limit($path.($query === [] ? '' : '?'.urldecode(http_build_query($query))), 1020),
            'http_status' => $response?->status(),
            'outcome' => match (true) {
                // Tanpa respons: gagal di jaringan, atau tidak pernah dikirim
                // karena token tidak bisa didapat (kredensial ditolak / jeda).
                $response === null => $failure?->reason === SatusehatException::UNREACHABLE ? 'unreachable' : 'not_sent',
                $response->serverError() => 'server_error',
                $response->clientError() => 'client_error',
                default => 'success',
            },
            'duration_ms' => $durationMs,
            'attempts' => $attempts,
            'response_body' => $archiveResponse ? $json : null,
            'response_summary' => ! $archiveResponse && $summarize !== null && $json !== null ? $summarize($json) : null,
            'error' => $failure?->getMessage(),
            'channel' => Context::getHidden('audit_channel') ?? (request()->route() !== null ? 'http' : 'console'),
            'initiated_by' => Auth::guard('web')->id(),
            'request_id' => Context::get('request_id'),
        ]);
    }
}
