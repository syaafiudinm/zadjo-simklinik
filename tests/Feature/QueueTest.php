<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Exceptions\HardDeleteForbiddenException;
use App\Exceptions\InvalidQueueTransitionException;
use App\Exceptions\QueueTicketException;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Support\Queue\QueueCaller;
use App\Support\Queue\QueueTicketIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-06 — Antrian: skema, penomoran atomik, status
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->tenant = $this->createTenant('klinik-melati');
});

function issueTicket(Tenant $tenant, ?Patient $patient = null, string $poli = 'UMUM', QueuePriority $priority = QueuePriority::None): QueueEntry
{
    return $tenant->run(fn () => app(QueueTicketIssuer::class)->issue(
        $patient ?? Patient::factory()->create(),
        Polyclinic::where('code', $poli)->firstOrFail(),
        $priority,
    ));
}

function poliOf(Tenant $tenant, string $code): Polyclinic
{
    return $tenant->run(fn () => Polyclinic::where('code', $code)->firstOrFail());
}

// ─── Penomoran ───────────────────────────────────────────────────────────

it('memberi nomor berurutan per poli dengan prefix poli', function () {
    $this->travelTo('2026-06-01 08:00:00 Asia/Makassar');

    $codes = [
        issueTicket($this->tenant)->display_code,
        issueTicket($this->tenant)->display_code,
        issueTicket($this->tenant, poli: 'GIGI')->display_code,
        issueTicket($this->tenant)->display_code,
    ];

    expect($codes)->toBe(['A-001', 'A-002', 'G-001', 'A-003']);

    $entry = $this->tenant->run(fn () => QueueEntry::query()->where('display_code', 'G-001')->sole());
    expect($entry->queue_date->toDateString())->toBe('2026-06-01')
        ->and($entry->status)->toBe(QueueStatus::Waiting)
        ->and($entry->priority)->toBe(QueuePriority::None);
});

it('mengulang nomor dari 001 pada pukul 00.30 WITA, walau tanggal UTC server belum berganti', function () {
    $this->travelTo('2026-06-01 23:30:00 Asia/Makassar');
    issueTicket($this->tenant);
    expect(issueTicket($this->tenant)->display_code)->toBe('A-002');

    // 00.30 WITA = 16.30 UTC hari sebelumnya.
    $this->travelTo('2026-06-02 00:30:00 Asia/Makassar');
    expect(now('UTC')->toDateString())->toBe('2026-06-01');

    $first = issueTicket($this->tenant);
    expect($first->display_code)->toBe('A-001')
        ->and($first->getRawOriginal('queue_date'))->toStartWith('2026-06-02');
});

it('mengikuti zona waktu klinik masing-masing', function () {
    $this->tenant->settings()->create(['key' => 'clinic.timezone', 'value' => 'Asia/Jakarta']);
    $this->tenant->refresh()->load('settings');

    // 23.30 WIB = 00.30 WITA: klinik di Jakarta masih di hari yang sama.
    $this->travelTo('2026-06-01 23:30:00 Asia/Jakarta');

    expect(issueTicket($this->tenant)->getRawOriginal('queue_date'))->toStartWith('2026-06-01');
});

it('menulis nomor di atas 999 utuh, tanpa dipotong', function () {
    expect(QueueEntry::displayCode('A', 7))->toBe('A-007')
        ->and(QueueEntry::displayCode('KIA', 42))->toBe('KIA-042')
        ->and(QueueEntry::displayCode('A', 1000))->toBe('A-1000');
});

it('tidak pernah menerbitkan nomor yang sama walau 20 pengambilan berjalan paralel', function () {
    // Proses PHP sungguhan, masing-masing dengan koneksi MySQL sendiri.
    $patients = $this->tenant->run(fn () => Patient::factory()->count(20)->create()->pluck('id')->all());
    $umum = poliOf($this->tenant, 'UMUM');
    $script = base_path('tests/Fixtures/issue_queue_tickets.php');

    $results = Process::pool(function ($pool) use ($patients, $umum, $script) {
        foreach (array_chunk($patients, 2) as $pair) {
            $pool->command(['php', $script, $this->tenant->id, (string) $umum->id, ...$pair]);
        }
    })->start()->wait();

    $codes = $results->collect()
        ->each(fn ($result) => expect($result->successful())->toBeTrue($result->errorOutput()))
        ->flatMap(fn ($result) => array_filter(explode(PHP_EOL, trim($result->output()))));

    expect($codes)->toHaveCount(20)
        ->and($codes->unique())->toHaveCount(20)
        ->and($codes->sort()->values()->all())->toBe(collect(range(1, 20))->map(fn ($n) => sprintf('A-%03d', $n))->all());
});

it('tidak menerbitkan nomor kedua untuk pasien yang masih mengantri di poli yang sama hari ini', function () {
    $patient = $this->tenant->run(fn () => Patient::factory()->create());
    $first = issueTicket($this->tenant, $patient);

    expect(fn () => issueTicket($this->tenant, $patient))->toThrow(QueueTicketException::class, 'sudah memegang nomor A-001');

    // Poli lain boleh; poli yang sama boleh lagi setelah kunjungan pertama selesai.
    expect(issueTicket($this->tenant, $patient, 'GIGI')->display_code)->toBe('G-001');
    $this->tenant->run(fn () => $first->transitionTo(QueueStatus::Cancelled));
    expect(issueTicket($this->tenant, $patient)->display_code)->toBe('A-002');
});

it('menolak antrian ke poli yang tidak aktif', function () {
    $this->tenant->run(fn () => Polyclinic::where('code', 'KIA')->update(['is_active' => false]));

    expect(fn () => issueTicket($this->tenant, poli: 'KIA'))->toThrow(QueueTicketException::class, 'tidak aktif');
});

// ─── Status ──────────────────────────────────────────────────────────────

it('menjalankan alur menunggu → dipanggil → dilayani → selesai dengan cap waktu dan petugas', function () {
    $entry = issueTicket($this->tenant);
    $nurse = $this->createTenantUser($this->tenant, 'nurse');

    $this->tenant->run(function () use ($entry, $nurse) {
        $entry->transitionTo(QueueStatus::Called, $nurse);
        expect($entry->status)->toBe(QueueStatus::Called)
            ->and($entry->called_at)->not->toBeNull()
            ->and($entry->call_count)->toBe(1)
            ->and($entry->handled_by)->toBe($nurse->id);

        $entry->transitionTo(QueueStatus::Serving, $nurse);
        $entry->transitionTo(QueueStatus::Done, $nurse);

        $fresh = $entry->fresh();
        expect($fresh->status)->toBe(QueueStatus::Done)
            ->and($fresh->serving_at)->not->toBeNull()
            ->and($fresh->finished_at)->not->toBeNull();
    });
});

it('menolak transisi status yang tidak sah', function (array $path, QueueStatus $illegal) {
    $entry = issueTicket($this->tenant);

    $this->tenant->run(function () use ($entry, $path, $illegal) {
        foreach ($path as $status) {
            $entry->transitionTo($status);
        }
        $before = $entry->fresh()->status;

        expect(fn () => $entry->transitionTo($illegal))->toThrow(InvalidQueueTransitionException::class);
        expect($entry->fresh()->status)->toBe($before);
    });
})->with([
    'selesai → menunggu' => [[QueueStatus::Called, QueueStatus::Serving, QueueStatus::Done], QueueStatus::Waiting],
    'selesai → batal' => [[QueueStatus::Called, QueueStatus::Serving, QueueStatus::Done], QueueStatus::Cancelled],
    'menunggu → dilayani (lompat panggil)' => [[], QueueStatus::Serving],
    'menunggu → selesai' => [[], QueueStatus::Done],
    'dilayani → batal' => [[QueueStatus::Called, QueueStatus::Serving], QueueStatus::Cancelled],
    'batal → menunggu' => [[QueueStatus::Cancelled], QueueStatus::Waiting],
    'dipanggil → dipanggil' => [[QueueStatus::Called], QueueStatus::Called],
]);

it('mengembalikan pasien tidak hadir ke antrian dengan nomor yang sama', function () {
    $entry = issueTicket($this->tenant);

    $this->tenant->run(function () use ($entry) {
        $entry->transitionTo(QueueStatus::Called);
        $entry->transitionTo(QueueStatus::NoShow);
        expect($entry->finished_at)->not->toBeNull();

        $entry->transitionTo(QueueStatus::Waiting);
        expect($entry->status)->toBe(QueueStatus::Waiting)
            ->and($entry->finished_at)->toBeNull()
            ->and($entry->display_code)->toBe('A-001');

        $entry->transitionTo(QueueStatus::Called);
        expect($entry->call_count)->toBe(2);
    });
});

it('memutuskan transisi dari status di database, bukan dari salinan model yang basi', function () {
    $entry = issueTicket($this->tenant);

    $this->tenant->run(function () use ($entry) {
        // Petugas lain sudah memanggil pasien ini; salinan $stale masih "menunggu".
        $stale = QueueEntry::findOrFail($entry->id);
        $entry->transitionTo(QueueStatus::Called);

        expect($stale->status)->toBe(QueueStatus::Waiting)
            ->and(fn () => $stale->transitionTo(QueueStatus::Called))->toThrow(InvalidQueueTransitionException::class, 'Dipanggil');
        expect(QueueEntry::findOrFail($entry->id)->call_count)->toBe(1);
    });
});

// ─── Riwayat tanpa hapus & audit ─────────────────────────────────────────

it('tidak bisa menghapus nomor antrian, di model maupun di database', function () {
    $entry = issueTicket($this->tenant);

    $this->tenant->run(function () use ($entry) {
        expect(fn () => $entry->delete())->toThrow(HardDeleteForbiddenException::class);
        expectDenied(fn () => DB::table('queue_entries')->delete());
        expect(QueueEntry::count())->toBe(1);
    });
});

it('mencatat penerbitan dan perubahan status di jejak audit tanpa nama pasien', function () {
    $patient = $this->tenant->run(fn () => Patient::factory()->create(['name' => 'Budi Santoso']));
    $entry = issueTicket($this->tenant, $patient);
    $this->tenant->run(fn () => $entry->transitionTo(QueueStatus::Called));

    $this->tenant->run(function () {
        $logs = AuditLog::query()->where('auditable_type', (new QueueEntry)->getMorphClass())->orderBy('id')->get();

        expect($logs->pluck('event')->all())->toBe([AuditEvent::Created, AuditEvent::Updated])
            ->and($logs->first()->auditable_label)->toStartWith('Antrian A-001 ')
            ->and($logs->last()->new_values['status'])->toBe('called')
            ->and(json_encode($logs->toArray()))->not->toContain('Budi Santoso');
    });
});

// ─── Dari halaman Pendaftaran ────────────────────────────────────────────

it('mengambil nomor antrian dari halaman pendaftaran dan menampilkan karcisnya', function () {
    $registrar = $this->createTenantUser($this->tenant, 'registrar');
    $patient = $this->tenant->run(fn () => Patient::factory()->create());
    issueTicket($this->tenant); // satu pasien lain sudah menunggu
    $umum = poliOf($this->tenant, 'UMUM');
    $page = $this->tenantUrl($this->tenant, '/registration?patient='.$patient->id);

    $this->actingAs($registrar)->from($page)
        ->post($this->tenantUrl($this->tenant, '/queue-entries'), [
            'patient_id' => $patient->id, 'polyclinic_id' => $umum->id, 'priority' => 'elderly',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect($page)
        ->assertSessionHas('issuedTicket', fn (array $ticket) => $ticket['displayCode'] === 'A-002'
            && $ticket['priority'] === 'Lansia'
            && $ticket['waitingAhead'] === 1
            && $ticket['patient']['medicalRecordNumber'] === $patient->medical_record_number);

    $this->actingAs($registrar)->get($page)
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->where('registered.id', $patient->id)
            ->where('issuedTicket.displayCode', 'A-002')
            ->where('polyclinics', fn ($list) => collect($list)->firstWhere('id', $umum->id)['waiting'] === 2));
});

it('menampilkan alasan penolakan di poli yang dipilih bila pasien sudah mengantri', function () {
    $registrar = $this->createTenantUser($this->tenant, 'registrar');
    $patient = $this->tenant->run(fn () => Patient::factory()->create());
    issueTicket($this->tenant, $patient);
    // Diambil sebelum actingAs(): keluar dari $tenant->run() di antara login
    // dan request membuang pengguna yang sedang login.
    $umum = poliOf($this->tenant, 'UMUM');

    $this->actingAs($registrar)
        ->from($this->tenantUrl($this->tenant, '/registration?patient='.$patient->id))
        ->post($this->tenantUrl($this->tenant, '/queue-entries'), [
            'patient_id' => $patient->id, 'polyclinic_id' => $umum->id, 'priority' => 'none',
        ])
        ->assertSessionHasErrors(['polyclinic_id' => 'Pasien ini sudah memegang nomor A-001 di Poli Umum hari ini (Menunggu).']);
});

it('hanya mengizinkan peran dengan queue.create mengambil nomor', function (string $role) {
    $patient = $this->tenant->run(fn () => Patient::factory()->create());
    $umum = poliOf($this->tenant, 'UMUM');

    $this->actingAs($this->createTenantUser($this->tenant, $role))
        ->post($this->tenantUrl($this->tenant, '/queue-entries'), [
            'patient_id' => $patient->id, 'polyclinic_id' => $umum->id, 'priority' => 'none',
        ])
        ->assertForbidden();

    $this->tenant->run(fn () => expect(QueueEntry::count())->toBe(0));
})->with(['nurse', 'clinic_admin', 'cashier']);

it('menampilkan riwayat antrian di detail pasien bagi yang berhak melihat antrian', function () {
    $patient = $this->tenant->run(fn () => Patient::factory()->create());
    issueTicket($this->tenant, $patient, 'GIGI', QueuePriority::Pregnant);

    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->has('queueHistory', 1)
            ->where('queueHistory.0.displayCode', 'G-001')
            ->where('queueHistory.0.polyclinic', 'Poli Gigi')
            ->where('queueHistory.0.priority', 'Ibu hamil'));

    // Kasir melihat identitas pasien, tetapi tidak antriannya.
    $this->freshProcess();
    $this->actingAs($this->createTenantUser($this->tenant, 'cashier'))
        ->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
        ->assertInertia(fn (AssertableInertia $p) => $p->where('queueHistory', null));
});

it('mengabaikan parameter pasien yang bukan UUID atau tidak ada di halaman pendaftaran', function (string $id) {
    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->get($this->tenantUrl($this->tenant, '/registration?patient='.$id))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('registered', null));
})->with(['bukan-uuid', '01936f3e-0000-7000-8000-000000000000']);

it('mengubah waktu UTC menjadi tanggal menurut jam dinding klinik', function () {
    $at = CarbonImmutable::parse('2026-06-01 16:30:00', 'UTC'); // 00.30 WITA tanggal 2

    expect($this->tenant->run(fn () => app(QueueTicketIssuer::class)->clinicDate($at)))->toBe('2026-06-02');
});

/*
|--------------------------------------------------------------------------
| S2-07 — Layar petugas antrian
|--------------------------------------------------------------------------
*/

function callNext(Tenant $tenant, string $poli = 'UMUM'): ?QueueEntry
{
    return $tenant->run(fn () => app(QueueCaller::class)->callNext(Polyclinic::where('code', $poli)->firstOrFail()));
}

function queueBoardUrl(Tenant $tenant, string $path = '/queue'): string
{
    return test()->tenantUrl($tenant, $path);
}

// ─── Urutan panggil ─────────────────────────────────────────────────────

it('memanggil gawat darurat lebih dulu, lalu lansia/hamil/disabilitas setara, lalu nomor urut', function () {
    issueTicket($this->tenant);                                         // A-001
    issueTicket($this->tenant, priority: QueuePriority::Pregnant);      // A-002
    issueTicket($this->tenant);                                         // A-003
    issueTicket($this->tenant, priority: QueuePriority::Emergency);     // A-004
    issueTicket($this->tenant, priority: QueuePriority::Elderly);       // A-005
    issueTicket($this->tenant, priority: QueuePriority::Disability);    // A-006

    $order = collect(range(1, 6))->map(fn () => callNext($this->tenant)?->display_code)->all();

    // Dalam satu tingkat prioritas, nomor lebih kecil lebih dulu — tidak ada
    // urutan antar jenis prioritas (keputusan S2-07).
    expect($order)->toBe(['A-004', 'A-002', 'A-005', 'A-006', 'A-001', 'A-003'])
        ->and(callNext($this->tenant))->toBeNull();
});

it('hanya memanggil antrian poli itu, hari ini, yang masih menunggu', function () {
    $this->travelTo('2026-06-01 15:00:00 Asia/Makassar');
    issueTicket($this->tenant); // A-001 kemarin, terlewat

    $this->travelTo('2026-06-02 08:00:00 Asia/Makassar');
    issueTicket($this->tenant, poli: 'GIGI');
    $cancelled = issueTicket($this->tenant);
    $this->tenant->run(fn () => $cancelled->transitionTo(QueueStatus::Cancelled));
    $waiting = issueTicket($this->tenant);

    expect(callNext($this->tenant)?->id)->toBe($waiting->id)
        ->and(callNext($this->tenant))->toBeNull();
});

it('tidak pernah memanggil pasien yang sama walau beberapa petugas menekan panggil bersamaan', function () {
    // Proses PHP sungguhan, masing-masing dengan koneksi MySQL sendiri.
    collect(range(1, 20))->each(fn ($n) => issueTicket(
        $this->tenant,
        priority: $n % 5 === 0 ? QueuePriority::Emergency : QueuePriority::None,
    ));
    $umum = poliOf($this->tenant, 'UMUM');
    $script = base_path('tests/Fixtures/call_next_queue.php');

    $results = Process::pool(function ($pool) use ($umum, $script) {
        foreach (range(1, 5) as $_) {
            $pool->command(['php', $script, $this->tenant->id, (string) $umum->id, '4']);
        }
    })->start()->wait();

    $codes = $results->collect()
        ->each(fn ($result) => expect($result->successful())->toBeTrue($result->errorOutput()))
        ->flatMap(fn ($result) => array_filter(explode(PHP_EOL, trim($result->output()))));

    // 20 panggilan untuk 20 pasien: tidak ada yang dipanggil dua kali, dan
    // tidak ada petugas yang keliru mendapat "antrian kosong".
    expect($codes)->toHaveCount(20)
        ->and($codes)->not->toContain('-')
        ->and($codes->unique())->toHaveCount(20);

    $this->tenant->run(fn () => expect(QueueEntry::where('status', QueueStatus::Called)->where('call_count', 1)->count())->toBe(20));
});

it('melewati pasien teratas yang sedang dibatalkan petugas lain, bukan gagal', function () {
    $top = issueTicket($this->tenant);
    $second = issueTicket($this->tenant);

    $holder = Process::start(['php', base_path('tests/Fixtures/hold_and_cancel_queue_entry.php'), $this->tenant->id, $top->id, '1500']);
    $deadline = microtime(true) + 10;
    while (! str_contains($holder->output(), 'locked')) {
        expect($holder->running() && microtime(true) < $deadline)->toBeTrue($holder->errorOutput());
        usleep(20_000);
    }

    // Menunggu pembatalan commit, lalu memilih dari keadaan terbaru.
    expect(callNext($this->tenant)?->id)->toBe($second->id);

    expect($holder->wait()->successful())->toBeTrue($holder->errorOutput());
    $this->tenant->run(fn () => expect($top->fresh()->status)->toBe(QueueStatus::Cancelled));
});

// ─── Panggil ulang & prioritas ─────────────────────────────────────────

it('memanggil ulang tanpa mengubah status, memperbarui waktu panggil dan jumlah panggilan', function () {
    $this->travelTo('2026-06-01 08:00:00 Asia/Makassar');
    $entry = issueTicket($this->tenant);
    $nurse = $this->createTenantUser($this->tenant, 'nurse');

    $this->tenant->run(function () use ($entry, $nurse) {
        expect(fn () => $entry->recall())->toThrow(InvalidQueueTransitionException::class, 'hanya antrian yang sedang dipanggil');

        $entry->transitionTo(QueueStatus::Called);
        $this->travel(3)->minutes();
        $entry->recall($nurse);

        $fresh = $entry->fresh();
        expect($fresh->status)->toBe(QueueStatus::Called)
            ->and($fresh->call_count)->toBe(2)
            ->and($fresh->called_at->format('H:i'))->toBe(now()->format('H:i'))
            ->and($fresh->handled_by)->toBe($nurse->id);

        $entry->transitionTo(QueueStatus::Serving);
        expect(fn () => $entry->recall())->toThrow(InvalidQueueTransitionException::class);
    });
});

it('mengubah prioritas hanya selama menunggu, dan mencatat perubahannya beserta petugasnya', function () {
    $entry = issueTicket($this->tenant);
    $registrar = $this->createTenantUser($this->tenant, 'registrar');

    $this->actingAs($registrar)
        ->patch(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/priority"), ['priority' => 'emergency'])
        ->assertSessionHas('success');

    $this->tenant->run(function () use ($entry, $registrar) {
        expect($entry->fresh()->priority)->toBe(QueuePriority::Emergency);

        $log = AuditLog::query()
            ->where('auditable_type', (new QueueEntry)->getMorphClass())
            ->where('event', AuditEvent::Updated)
            ->sole();
        expect($log->old_values)->toBe(['priority' => 'none'])
            ->and($log->new_values)->toBe(['priority' => 'emergency'])
            ->and($log->actor_id)->toBe($registrar->id);

        $entry->transitionTo(QueueStatus::Called);
        expect(fn () => $entry->changePriority(QueuePriority::Elderly))
            ->toThrow(InvalidQueueTransitionException::class, 'prioritas hanya bisa diubah selama pasien menunggu');
    });
});

// ─── Layar petugas (HTTP) ──────────────────────────────────────────────

it('menampilkan antrian poli terpilih: sedang dipanggil, menunggu dalam urutan panggil, dan yang selesai', function () {
    issueTicket($this->tenant);                                     // A-001
    issueTicket($this->tenant, priority: QueuePriority::Emergency); // A-002
    issueTicket($this->tenant);                                     // A-003
    issueTicket($this->tenant, priority: QueuePriority::Elderly);   // A-004
    issueTicket($this->tenant, poli: 'GIGI');
    $done = issueTicket($this->tenant);                             // A-005
    $this->tenant->run(function () use ($done) {
        $done->transitionTo(QueueStatus::Called);
        $done->transitionTo(QueueStatus::Serving);
        $done->transitionTo(QueueStatus::Done);
    });
    callNext($this->tenant); // A-002 (gawat darurat)
    $umum = poliOf($this->tenant, 'UMUM');

    $this->actingAs($this->createTenantUser($this->tenant, 'nurse'))
        ->get(queueBoardUrl($this->tenant, "/queue?polyclinic={$umum->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Queue/Index')
            ->where('selectedPolyclinicId', $umum->id)
            ->where('polyclinics', fn ($list) => collect($list)->firstWhere('id', $umum->id)['waiting'] === 3
                && collect($list)->firstWhere('id', $umum->id)['inProgress'] === 1)
            ->where('queue.inProgress.0.displayCode', 'A-002')
            ->where('queue.inProgress.0.allowedTransitions', ['serving', 'no_show', 'cancelled'])
            ->where('queue.waiting', fn ($w) => collect($w)->pluck('displayCode')->all() === ['A-004', 'A-001', 'A-003'])
            ->where('queue.finished.0.displayCode', 'A-005')
            ->where('queue.finished.0.status.value', 'done'));
});

it('memanggil berikutnya lewat layar dan memberi tahu bila tidak ada yang menunggu', function () {
    issueTicket($this->tenant);
    issueTicket($this->tenant, priority: QueuePriority::Emergency);
    $umum = poliOf($this->tenant, 'UMUM');
    $practitioner = $this->createTenantUser($this->tenant, 'practitioner');
    $url = queueBoardUrl($this->tenant, "/queue/{$umum->id}/call-next");

    $this->actingAs($practitioner)->post($url)->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Memanggil A-002'));
    $this->actingAs($practitioner)->post($url)->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Memanggil A-001'));
    $this->actingAs($practitioner)->post($url)->assertSessionHas('error', 'Tidak ada pasien yang menunggu di Poli Umum.');

    $this->tenant->run(fn () => expect(QueueEntry::where('handled_by', $practitioner->id)->count())->toBe(2));
});

it('menjalankan layani, selesai, tidak hadir, dan kembali menunggu lewat layar', function () {
    $entry = issueTicket($this->tenant);
    $other = issueTicket($this->tenant);
    $nurse = $this->createTenantUser($this->tenant, 'nurse');
    $to = fn (QueueEntry $e, string $status) => $this->actingAs($nurse)
        ->post(queueBoardUrl($this->tenant, "/queue-entries/{$e->id}/transition"), ['to' => $status]);

    callNext($this->tenant);
    $to($entry, 'serving')->assertSessionHas('success', 'A-001: Dilayani.');
    $to($entry, 'done')->assertSessionHas('success');

    callNext($this->tenant);
    $to($other, 'no_show')->assertSessionHas('success');
    $to($other, 'waiting')->assertSessionHas('success');

    $this->tenant->run(function () use ($entry, $other) {
        expect($entry->fresh()->status)->toBe(QueueStatus::Done)
            ->and($other->fresh()->status)->toBe(QueueStatus::Waiting);
    });
});

it('menolak transisi yang sudah tidak berlaku dengan pesan, tanpa mengubah apa pun', function () {
    $entry = issueTicket($this->tenant);
    $nurse = $this->createTenantUser($this->tenant, 'nurse');

    // Layar petugas lain belum diperbarui: ia menekan "Selesai" untuk pasien yang masih menunggu.
    $this->actingAs($nurse)
        ->post(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/transition"), ['to' => 'done'])
        ->assertSessionHas('error', 'Antrian A-001 berstatus Menunggu dan tidak dapat diubah menjadi Selesai.');

    $this->tenant->run(fn () => expect($entry->fresh()->status)->toBe(QueueStatus::Waiting));
});

it('tidak membolehkan memanggil nomor tertentu yang melompati urutan prioritas', function () {
    $entry = issueTicket($this->tenant);
    issueTicket($this->tenant, priority: QueuePriority::Emergency);

    $this->actingAs($this->createTenantUser($this->tenant, 'nurse'))
        ->post(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/transition"), ['to' => 'called'])
        ->assertSessionHasErrors('to');

    $this->tenant->run(fn () => expect($entry->fresh()->status)->toBe(QueueStatus::Waiting));
});

it('hanya mengizinkan peran antrian membuka dan mengubah antrian', function (string $role) {
    $entry = issueTicket($this->tenant);
    $umum = poliOf($this->tenant, 'UMUM');
    $user = $this->createTenantUser($this->tenant, $role);

    $this->actingAs($user)->get(queueBoardUrl($this->tenant))->assertForbidden();
    $this->actingAs($user)->post(queueBoardUrl($this->tenant, "/queue/{$umum->id}/call-next"))->assertForbidden();
    $this->actingAs($user)->post(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/transition"), ['to' => 'cancelled'])->assertForbidden();
    $this->actingAs($user)->post(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/recall"))->assertForbidden();
    $this->actingAs($user)->patch(queueBoardUrl($this->tenant, "/queue-entries/{$entry->id}/priority"), ['priority' => 'emergency'])->assertForbidden();

    $this->tenant->run(fn () => expect($entry->fresh()->status)->toBe(QueueStatus::Waiting)
        ->and($entry->fresh()->priority)->toBe(QueuePriority::None));
})->with(['cashier', 'clinic_admin', 'pharmacist']);

it('membuka layar antrian bagi pendaftaran, perawat, dan dokter', function (string $role) {
    $this->actingAs($this->createTenantUser($this->tenant, $role))
        ->get(queueBoardUrl($this->tenant))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Queue/Index')->whereNot('selectedPolyclinicId', null));
})->with(['registrar', 'nurse', 'practitioner']);

// ─── Pengaturan klinik ─────────────────────────────────────────────────

it('menyarankan prioritas lansia secara bawaan, dan klinik bisa mematikannya', function () {
    $registrar = $this->createTenantUser($this->tenant, 'registrar');

    $this->actingAs($registrar)->get(queueBoardUrl($this->tenant, '/registration'))
        ->assertInertia(fn (AssertableInertia $p) => $p->where('suggestElderlyPriority', true));

    $this->tenant->settings()->create(['key' => 'queue.suggest_elderly_priority', 'value' => false]);

    $this->freshProcess();
    $this->actingAs($registrar)->get(queueBoardUrl($this->tenant, '/registration'))
        ->assertInertia(fn (AssertableInertia $p) => $p->where('suggestElderlyPriority', false));
});
