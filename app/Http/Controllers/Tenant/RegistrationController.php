<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\ConsentMethod;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Enums\Sex;
use App\Exceptions\InvalidNikException;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Patients\Nik;
use App\Support\Patients\NikLookupReceipt;
use App\Support\Patients\PatientRegistrar;
use App\Support\Queue\QueueTicketIssuer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman Pendaftaran (S2-04).
 *
 * Pencarian NIK (`lookup`) dan penyimpanan (`store`) sengaja dua endpoint:
 * SATUSEHAT yang lambat hanya boleh memperlambat tombol Cari, tidak pernah
 * tombol Simpan. Lihat PatientRegistrar.
 */
class RegistrationController extends Controller
{
    /** Alasan identitas sementara yang paling sering (FR-M1.4). Petugas tetap boleh menulis sendiri. */
    private const TEMPORARY_REASONS = [
        'Bayi baru lahir, belum punya NIK',
        'Warga negara asing',
        'Pasien tidak sadar, identitas belum diketahui',
    ];

    public function create(Request $request, QueueTicketIssuer $issuer): Response
    {
        Gate::authorize('patient.create');

        $tenant = $this->tenant();

        return Inertia::render('Registration/Create', [
            'consent' => $tenant->patientConsent(),
            'consentMethods' => array_map(fn (ConsentMethod $m) => ['value' => $m->value, 'label' => $m->label()], ConsentMethod::cases()),
            'sexes' => array_map(fn (Sex $s) => ['value' => $s->value, 'label' => $s->label()], Sex::cases()),
            'temporaryReasons' => self::TEMPORARY_REASONS,
            'satusehat' => [
                'configured' => $tenant->satusehatCredential() !== null,
                'fakeMode' => (bool) config('satusehat.fake'),
            ],
            // Diisi sekali setelah redirect dari store().
            // Pasien yang sedang diantrikan: baru disimpan, atau dibuka ulang
            // dari URL. Hanya ringkasan (tanpa NIK/alamat), jadi bukan akses
            // rekam medis yang diaudit.
            'registered' => $this->patientFromQuery($request),
            'justRegistered' => (bool) $request->session()->get('justRegistered', false),
            'possibleDuplicates' => $request->session()->get('possibleDuplicates', []),
            // Langkah antrian (S2-06): hanya untuk yang boleh mengambil nomor.
            'polyclinics' => Gate::allows('queue.create') ? $this->polyclinics($issuer) : [],
            'queuePriorities' => array_map(fn (QueuePriority $p) => ['value' => $p->value, 'label' => $p->label()], QueuePriority::cases()),
            'suggestElderlyPriority' => $tenant->suggestsElderlyPriority(),
            'issuedTicket' => $request->session()->get('issuedTicket'),
        ]);
    }

    /**
     * Langkah "Cari". Respons hanya berisi yang dibutuhkan form; nomor IHS
     * tidak pernah dikirim ke browser — ia ada di dalam kuitansi terenkripsi.
     */
    public function lookup(Request $request, PatientRegistrar $registrar): JsonResponse
    {
        Gate::authorize('patient.create');

        $request->validate(['nik' => ['required', 'string', 'max:32']]);

        try {
            $nik = Nik::parse((string) $request->input('nik'));
        } catch (InvalidNikException $e) {
            throw ValidationException::withMessages(['nik' => $e->getMessage()]);
        }

        $result = $registrar->lookup($nik);

        $derived = ['birthDate' => $nik->birthDate->toDateString(), 'sex' => $nik->sex->value];

        if (isset($result['patient'])) {
            return response()->json(['status' => 'existing', 'patient' => self::summary($result['patient']), 'derived' => $derived]);
        }

        $receipt = $result['receipt'];

        return response()->json([
            'status' => match (true) {
                $receipt->ihsNumber !== null => 'found',
                $receipt->pendingReason === IhsPendingReason::NotFound => 'not_found',
                $receipt->pendingReason === IhsPendingReason::Ambiguous => 'ambiguous',
                default => 'unavailable',
            },
            'maskedName' => $receipt->maskedName,
            'message' => $result['message'],
            'receipt' => $receipt->seal(),
            'derived' => $derived,
        ]);
    }

    public function store(Request $request, PatientRegistrar $registrar): RedirectResponse
    {
        Gate::authorize('patient.create');
        Gate::authorize('consent.create');

        $tenant = $this->tenant();
        $consent = $tenant->patientConsent();

        $input = $request->validate([
            'has_nik' => ['required', 'boolean'],
            'nik' => ['exclude_unless:has_nik,true', 'required', 'string', 'max:32'],
            'temporary_reason' => ['exclude_unless:has_nik,false', 'required', 'string', 'min:5', 'max:255'],
            'lookup_receipt' => ['nullable', 'string', 'max:4096'],
            'name' => ['required', 'string', 'max:255'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'sex' => ['required', Rule::enum(Sex::class)],
            'mother_name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^[0-9+()\-\s]+$/'],
            'consent_method' => ['required', Rule::enum(ConsentMethod::class)],
            'consent_version' => ['required', 'string', Rule::in([$consent['version']])],
            'consent_given' => ['accepted'],
            'confirm_duplicate' => ['boolean'],
        ], [
            'nik.required' => 'NIK wajib diisi, atau pilih "Tanpa NIK".',
            'temporary_reason.required' => 'Alasan identitas sementara wajib diisi.',
            'birth_date.before_or_equal' => 'Tanggal lahir tidak boleh di masa depan.',
            'phone.regex' => 'Nomor telepon hanya berisi angka, spasi, +, -, dan tanda kurung.',
            'consent_version.in' => 'Teks persetujuan klinik baru saja berubah. Muat ulang halaman dan bacakan teks yang baru.',
            'consent_given.accepted' => 'Persetujuan pasien wajib dicatat sebelum data disimpan.',
        ]);

        $nik = null;
        if ($input['has_nik']) {
            try {
                $nik = Nik::parse($input['nik']);
            } catch (InvalidNikException $e) {
                throw ValidationException::withMessages(['nik' => $e->getMessage()]);
            }

            if (($existing = Patient::query()->where('nik', $nik->value)->first()) !== null) {
                throw ValidationException::withMessages(['nik' => self::duplicateNikMessage($existing)]);
            }
        }

        $identity = [
            'name' => trim(preg_replace('/\s+/u', ' ', $input['name']) ?? ''),
            'birth_date' => $input['birth_date'],
            'sex' => $input['sex'],
            'mother_name' => filled($input['mother_name'] ?? null) ? trim($input['mother_name']) : null,
            'address' => filled($input['address'] ?? null) ? trim($input['address']) : null,
            'phone' => filled($input['phone'] ?? null) ? trim($input['phone']) : null,
        ];

        if (! ($input['confirm_duplicate'] ?? false)) {
            $candidates = $registrar->possibleDuplicates($identity);

            if ($candidates->isNotEmpty()) {
                return back()
                    ->withErrors(['confirm_duplicate' => 'Ada pasien terdaftar dengan nama, tanggal lahir, dan nama ibu yang mirip. Periksa dulu; kalau memang orang yang berbeda, centang konfirmasi lalu simpan lagi.'])
                    ->with('possibleDuplicates', $candidates->map(fn (Patient $p) => self::summary($p))->all());
            }
        }

        $receipt = null;
        if ($nik !== null && filled($input['lookup_receipt'] ?? null)) {
            $receipt = NikLookupReceipt::open($input['lookup_receipt'], $tenant->getTenantKey(), $nik->value);

            // Kuitansi yang dikirim tapi tidak bisa dibuka berarti kedaluwarsa,
            // NIK-nya diganti setelah dicari, atau bukan milik klinik ini.
            // Jangan diam-diam disimpan sebagai "belum dicari".
            if ($receipt === null) {
                throw ValidationException::withMessages(['nik' => 'Hasil pencarian NIK sudah kedaluwarsa atau tidak cocok dengan NIK ini. Tekan "Cari" sekali lagi.']);
            }
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $patient = $registrar->register(
                $identity,
                $nik,
                $nik === null ? trim($input['temporary_reason']) : null,
                $receipt,
                ConsentMethod::from($input['consent_method']),
                $consent['version'],
                $user,
            );
        } catch (UniqueConstraintViolationException) {
            // Dua petugas menyimpan NIK yang sama bersamaan: pemeriksaan di
            // atas lolos untuk keduanya, indeks unik menolak yang kedua.
            $existing = Patient::query()->where('nik', $nik?->value)->first();

            throw ValidationException::withMessages(['nik' => $existing ? self::duplicateNikMessage($existing) : 'NIK ini baru saja didaftarkan petugas lain.']);
        }

        // Pasien dibawa di URL, bukan di flash sesi: kalau pengambilan nomor
        // antrian sesudahnya gagal validasi, back() kembali ke pasien yang sama.
        return redirect()->route('registration.create', ['patient' => $patient->id])
            ->with('success', 'Pasien tersimpan dengan nomor rekam medis '.$patient->medical_record_number.'.')
            ->with('justRegistered', true);
    }

    /** @return array<string, mixed>|null */
    private function patientFromQuery(Request $request): ?array
    {
        $id = $request->query('patient');

        if (! is_string($id) || ! Str::isUuid($id)) {
            return null;
        }

        $patient = Patient::query()->find($id);

        return $patient !== null ? self::summary($patient) : null;
    }

    /**
     * Poli aktif beserta jumlah yang masih menunggu hari ini, supaya petugas
     * bisa mengarahkan pasien ke poli yang lebih lengang kalau keluhannya
     * memungkinkan.
     *
     * @return list<array{id: int, name: string, prefix: string, waiting: int}>
     */
    private function polyclinics(QueueTicketIssuer $issuer): array
    {
        $waiting = QueueEntry::query()
            ->where('queue_date', $issuer->clinicDate())
            ->whereIn('status', [QueueStatus::Waiting, QueueStatus::Called])
            ->groupBy('polyclinic_id')
            ->selectRaw('polyclinic_id, COUNT(*) AS total')
            ->pluck('total', 'polyclinic_id');

        return Polyclinic::query()->where('is_active', true)->orderBy('name')->get()
            ->map(fn (Polyclinic $p) => ['id' => $p->id, 'name' => $p->name, 'prefix' => $p->queue_prefix, 'waiting' => (int) ($waiting[$p->id] ?? 0)])
            ->all();
    }

    /** @return array<string, mixed> */
    private static function summary(Patient $patient): array
    {
        return [
            'id' => $patient->id,
            'medicalRecordNumber' => $patient->medical_record_number,
            'name' => $patient->name,
            'birthDate' => $patient->birth_date->toDateString(),
            'sex' => $patient->sex->label(),
            'motherName' => $patient->mother_name,
            'identityStatus' => ['value' => $patient->identity_status->value, 'label' => $patient->identity_status->label()],
            'pendingReason' => $patient->identity_status === IdentityStatus::IhsPending ? $patient->ihs_pending_reason?->label() : null,
        ];
    }

    private static function duplicateNikMessage(Patient $existing): string
    {
        return "NIK ini sudah terdaftar atas pasien {$existing->medical_record_number}. Gunakan data pasien yang sudah ada.";
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return tenant();
    }
}
