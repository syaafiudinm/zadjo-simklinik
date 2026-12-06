<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\AuditEvent;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Enums\QueuePriority;
use App\Enums\Sex;
use App\Exceptions\InvalidNikException;
use App\Exceptions\SatusehatException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\QueueEntry;
use App\Models\User;
use App\Support\Patients\IhsRetrier;
use App\Support\Patients\IhsRetrySchedule;
use App\Support\Patients\Nik;
use App\Support\Patients\PatientSearch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Daftar, detail, dan amandemen identitas pasien (S2-05).
 *
 * Akses baca dicatat per rekam medis yang DIBUKA (detail dan form ubah,
 * middleware `audit.access:patient`), tidak per baris daftar (keputusan #16).
 * Karena daftar tidak diaudit per baris, ia hanya memuat yang dibutuhkan untuk
 * memilih pasien yang benar: NIK tersamar, tanpa alamat atau telepon.
 */
class PatientController extends Controller
{
    private const PER_PAGE = 25;

    /** Kolom identitas yang boleh diamandemen dari form. */
    private const AMENDABLE = ['nik', 'name', 'birth_date', 'sex', 'mother_name', 'address', 'phone'];

    public function index(Request $request, PatientSearch $search): Response
    {
        Gate::authorize('patient.view');

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in([...array_map(fn (IdentityStatus $s) => $s->value, IdentityStatus::cases()), PatientSearch::NEEDS_ACTION])],
        ]);

        $patients = $search->query($filters)
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Patient $patient) => [
                'id' => $patient->id,
                'medicalRecordNumber' => $patient->medical_record_number,
                'name' => $patient->name,
                'nikMasked' => $patient->nik !== null ? Nik::mask($patient->nik) : null,
                'birthDate' => $patient->birth_date->toDateString(),
                'sex' => $patient->sex->label(),
                'identityStatus' => self::status($patient),
            ]);

        return Inertia::render('Patients/Index', [
            'patients' => $patients,
            'filters' => array_merge(['q' => null, 'birth_date' => null, 'status' => null], $filters),
            'statuses' => [
                ...array_map(fn (IdentityStatus $s) => ['value' => $s->value, 'label' => $s->label()], IdentityStatus::cases()),
                // Pasien tertunda yang tidak akan selesai sendiri (S2-08).
                ['value' => PatientSearch::NEEDS_ACTION, 'label' => 'IHS tertunda — perlu tindakan'],
            ],
        ]);
    }

    public function show(Request $request, Patient $patient): Response
    {
        Gate::authorize('patient.view');

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Patients/Show', [
            'patient' => self::detail($patient),
            // Persetujuan punya permission sendiri: perawat melihat identitas
            // pasien, tetapi tidak perlu membaca riwayat persetujuannya.
            'consents' => $user->can('consent.view') ? self::consents($patient) : null,
            'amendments' => self::amendments($patient),
            'queueHistory' => $user->can('queue.view') ? self::queueHistory($patient) : null,
        ]);
    }

    public function edit(Patient $patient): Response
    {
        Gate::authorize('patient.update');

        return Inertia::render('Patients/Edit', [
            'patient' => self::detail($patient),
            'sexes' => array_map(fn (Sex $s) => ['value' => $s->value, 'label' => $s->label()], Sex::cases()),
            'reasonMinLength' => (int) config('simklinik.audit.amendment_reason_min_length'),
        ]);
    }

    /**
     * Amandemen identitas (FR-M22.4): perubahan wajib beralasan dan tercatat
     * di jejak audit dengan nilai sebelum dan sesudah, lewat ClinicalModel::amend().
     */
    public function update(Request $request, Patient $patient): RedirectResponse
    {
        Gate::authorize('patient.update');

        $min = (int) config('simklinik.audit.amendment_reason_min_length');

        $input = $request->validate([
            // NIK tidak bisa dihapus lewat amandemen: pasien ber-NIK tidak
            // pernah kembali menjadi identitas sementara.
            'nik' => [$patient->nik !== null ? 'required' : 'nullable', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:255'],
            'birth_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'sex' => ['required', Rule::enum(Sex::class)],
            'mother_name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^[0-9+()\-\s]+$/'],
            'reason' => ['required', 'string', "min:{$min}", 'max:500'],
        ], [
            'nik.required' => 'NIK tidak bisa dikosongkan. Pasien yang sudah ber-NIK tidak kembali menjadi identitas sementara.',
            'birth_date.before_or_equal' => 'Tanggal lahir tidak boleh di masa depan.',
            'phone.regex' => 'Nomor telepon hanya berisi angka, spasi, +, -, dan tanda kurung.',
            'reason.required' => 'Alasan perubahan wajib diisi.',
            'reason.min' => "Alasan perubahan minimal {$min} karakter.",
        ]);

        $attributes = [
            'name' => trim(preg_replace('/\s+/u', ' ', $input['name']) ?? ''),
            'birth_date' => $input['birth_date'],
            'sex' => $input['sex'],
            'mother_name' => filled($input['mother_name'] ?? null) ? trim($input['mother_name']) : null,
            'address' => filled($input['address'] ?? null) ? trim($input['address']) : null,
            'phone' => filled($input['phone'] ?? null) ? trim($input['phone']) : null,
        ];

        if (filled($input['nik'] ?? null)) {
            try {
                $nik = Nik::parse($input['nik']);
            } catch (InvalidNikException $e) {
                throw ValidationException::withMessages(['nik' => $e->getMessage()]);
            }

            if ($nik->value !== $patient->nik) {
                $owner = Patient::query()->where('nik', $nik->value)->first();
                if ($owner !== null) {
                    throw ValidationException::withMessages(['nik' => "NIK ini sudah terdaftar atas pasien {$owner->medical_record_number}."]);
                }

                $this->resetIdentityForNewNik($patient, $nik);
            }
        }

        // Nama yang tadinya tidak cocok dengan nama tersamar SATUSEHAT sudah
        // dibetulkan: kembali ke jadwal pencarian ulang dari awal (S2-08).
        if ($patient->identity_status === IdentityStatus::IhsPending
            && $patient->ihs_pending_reason === IhsPendingReason::NameMismatch
            && $attributes['name'] !== $patient->name) {
            $patient->forceFill([
                'ihs_pending_reason' => IhsPendingReason::NotChecked,
                'ihs_checked_at' => null,
                'ihs_attempts' => 0,
            ]);
        }

        try {
            $changed = $patient->amend(array_intersect_key($attributes, array_flip(self::AMENDABLE)), $input['reason']);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['nik' => 'NIK ini baru saja didaftarkan untuk pasien lain.']);
        }

        if (! $changed) {
            return redirect()->route('patients.show', $patient)->with('status', 'Tidak ada perubahan.');
        }

        return redirect()->route('patients.show', $patient)->with('success', 'Identitas pasien diperbarui. Perubahan dan alasannya tercatat di jejak audit.');
    }

    /**
     * "Cari ulang di SATUSEHAT" (S2-08). Hasilnya dipasang dengan aturan yang
     * sama dengan pendaftaran dan pencarian otomatis (IhsMatcher).
     */
    public function retryIhs(Patient $patient, IhsRetrier $retrier): RedirectResponse
    {
        Gate::authorize('patient.update');

        if ($patient->identity_status !== IdentityStatus::IhsPending) {
            return back()->with('error', 'Pasien ini tidak sedang menunggu nomor IHS.');
        }

        try {
            $retrier->retryOne($patient);
        } catch (SatusehatException $e) {
            return back()->with('error', $e->getMessage().' Status pasien tidak berubah.');
        }

        $patient->refresh();

        return $patient->identity_status === IdentityStatus::Verified
            ? back()->with('success', "Nomor IHS terpasang: {$patient->ihs_number}.")
            : back()->with('error', 'Masih tertunda: '.$patient->ihs_pending_reason?->label().'.');
    }

    /**
     * NIK baru berarti nomor IHS lama — kalau ada — milik NIK yang salah.
     * Identitas kembali ke `ihs_pending` dan dicari ulang (S2-08); identitas
     * sementara yang dilengkapi NIK juga masuk jalur yang sama (FR-M1.4).
     */
    private function resetIdentityForNewNik(Patient $patient, Nik $nik): void
    {
        $patient->forceFill([
            'nik' => $nik->value,
            'identity_status' => IdentityStatus::IhsPending,
            'ihs_number' => null,
            'ihs_checked_at' => null,
            'ihs_attempts' => 0,
            'ihs_pending_reason' => IhsPendingReason::NotChecked,
            'temporary_reason' => null,
        ]);
    }

    /** @return array{value: string, label: string, pendingReason: string|null, pendingReasonCode: string|null, needsReview: bool} */
    private static function status(Patient $patient): array
    {
        $reason = $patient->identity_status === IdentityStatus::IhsPending ? $patient->ihs_pending_reason : null;

        return [
            'value' => $patient->identity_status->value,
            'label' => $patient->identity_status->label(),
            'pendingReason' => $reason?->label(),
            'pendingReasonCode' => $reason?->value,
            // Perlu ditinjau: alasannya butuh petugas, atau pencarian otomatis
            // sudah berhenti tanpa hasil (S2-08).
            'needsReview' => $reason !== null
                && ($reason->needsReview() || app(IhsRetrySchedule::class)->isExhausted($patient)),
        ];
    }

    /** @return array<string, mixed> */
    private static function detail(Patient $patient): array
    {
        return [
            'id' => $patient->id,
            'medicalRecordNumber' => $patient->medical_record_number,
            'nik' => $patient->nik,
            'name' => $patient->name,
            'birthDate' => $patient->birth_date->toDateString(),
            'sex' => ['value' => $patient->sex->value, 'label' => $patient->sex->label()],
            'motherName' => $patient->mother_name,
            'address' => $patient->address,
            'phone' => $patient->phone,
            'identityStatus' => self::status($patient),
            'temporaryReason' => $patient->temporary_reason,
            'ihsNumber' => $patient->ihs_number,
            'ihsCheckedAt' => $patient->ihs_checked_at?->toIso8601String(),
            'ihsAttempts' => $patient->ihs_attempts,
            // Pencarian ulang otomatis (S2-08): kapan berikutnya, atau sudah berhenti.
            'ihsNextAttemptAt' => app(IhsRetrySchedule::class)->nextAttemptAt($patient)?->toIso8601String(),
            'ihsRetryStopped' => $patient->identity_status === IdentityStatus::IhsPending
                && app(IhsRetrySchedule::class)->isExhausted($patient),
            'registeredAt' => $patient->created_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function consents(Patient $patient): array
    {
        $consents = $patient->consents()->orderByDesc('recorded_at')->orderByDesc('id')->get();
        $recorders = User::query()->whereIn('id', $consents->pluck('recorded_by')->filter()->unique())->pluck('name', 'id');

        return $consents->map(fn (PatientConsent $consent) => [
            'id' => $consent->id,
            'textVersion' => $consent->text_version,
            'method' => $consent->method->label(),
            'recordedBy' => $recorders[$consent->recorded_by] ?? null,
            'recordedAt' => $consent->recorded_at->toIso8601String(),
        ])->values()->all();
    }

    /**
     * Kunjungan terakhir lewat antrian, terbaru dulu.
     *
     * @return list<array<string, mixed>>
     */
    private static function queueHistory(Patient $patient): array
    {
        return QueueEntry::query()
            ->with('polyclinic:id,name')
            ->where('patient_id', $patient->getKey())
            ->orderByDesc('queue_date')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (QueueEntry $entry) => [
                'id' => $entry->id,
                'queueDate' => $entry->queue_date->toDateString(),
                'displayCode' => $entry->display_code,
                'polyclinic' => $entry->polyclinic?->name,
                'status' => ['value' => $entry->status->value, 'label' => $entry->status->label()],
                'priority' => $entry->priority === QueuePriority::None ? null : $entry->priority->label(),
            ])
            ->all();
    }

    /**
     * Riwayat amandemen identitas pasien ini, dari jejak audit. Siapa yang
     * berhak melihat pasien berhak tahu bahwa — dan kenapa — identitasnya
     * pernah dikoreksi.
     *
     * @return list<array<string, mixed>>
     */
    private static function amendments(Patient $patient): array
    {
        return AuditLog::query()
            ->where('event', AuditEvent::Amended)
            ->where('auditable_type', $patient->getMorphClass())
            ->where('auditable_id', (string) $patient->getKey())
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'occurredAt' => $log->occurred_at->toIso8601String(),
                'actor' => $log->actor_label,
                'reason' => $log->reason,
                'changes' => collect($log->new_values ?? [])
                    ->map(fn ($new, string $field) => ['field' => $field, 'old' => $log->old_values[$field] ?? null, 'new' => $new])
                    ->values()
                    ->all(),
            ])
            ->all();
    }
}
