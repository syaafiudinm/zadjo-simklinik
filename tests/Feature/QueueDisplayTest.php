<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Enums\TenantStatus;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueDisplay;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Support\Queue\QueueCaller;
use App\Support\Queue\QueueTicketIssuer;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-09 — Display ruang tunggu
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->tenant = $this->createTenant('klinik-melati');
});

/** @return array{0: QueueDisplay, 1: string} */
function issueDisplay(Tenant $tenant, ?array $polyclinicCodes = null): array
{
    return $tenant->run(function () use ($polyclinicCodes) {
        $ids = $polyclinicCodes === null ? null : Polyclinic::whereIn('code', $polyclinicCodes)->pluck('id')->all();

        return QueueDisplay::issue('TV Ruang Tunggu', $ids, App\Models\User::firstOrFail());
    });
}

function ticketFor(Tenant $tenant, string $poli = 'UMUM', QueuePriority $priority = QueuePriority::None, array $patient = []): QueueEntry
{
    return $tenant->run(fn () => app(QueueTicketIssuer::class)->issue(
        Patient::factory()->create($patient),
        Polyclinic::where('code', $poli)->firstOrFail(),
        $priority,
    ));
}

function callNextAt(Tenant $tenant, string $poli = 'UMUM'): ?QueueEntry
{
    return $tenant->run(fn () => app(QueueCaller::class)->callNext(Polyclinic::where('code', $poli)->firstOrFail()));
}

function displayPage($test, Tenant $tenant, string $token)
{
    return $test->get($test->tenantUrl($tenant, "/display/{$token}"));
}

// ─── Token ───────────────────────────────────────────────────────────────

it('membuat display dan menampilkan alamatnya sekali; database hanya menyimpan hash token', function () {
    $admin = $this->adminOf($this->tenant);

    $url = null;
    $this->actingAs($admin)
        ->post($this->tenantUrl($this->tenant, '/settings/displays'), ['name' => 'TV Ruang Tunggu'])
        ->assertRedirect($this->tenantUrl($this->tenant, '/settings/displays'))
        ->assertSessionHas('issuedDisplayUrl', function (string $issued) use (&$url) {
            $url = $issued;

            return (bool) preg_match('#^'.preg_quote($this->tenantUrl($this->tenant, '/display/'), '#').'[A-Za-z0-9]{48}$#', $issued);
        });

    $token = substr($url, -48);

    $this->tenant->run(function () use ($token, $admin) {
        $row = QueueDisplay::query()->sole();
        expect($row->getAttribute('token_hash'))->toBe(hash('sha256', $token))
            ->and($row->polyclinic_ids)->toBeNull()
            ->and($row->getAttribute('created_by'))->toBe($admin->id);

        $log = AuditLog::query()->where('auditable_type', (new QueueDisplay)->getMorphClass())->sole();
        expect($log->event)->toBe(AuditEvent::Created)
            ->and(json_encode($log->toArray()))->not->toContain($token)
            ->not->toContain(hash('sha256', $token));
    });

    // Halaman daftar sesudahnya tidak pernah menampilkan token lagi.
    $this->actingAs($admin)->get($this->tenantUrl($this->tenant, '/settings/displays'));
    $this->actingAs($admin)->get($this->tenantUrl($this->tenant, '/settings/displays'))
        ->assertInertia(fn (AssertableInertia $p) => $p->where('issuedUrl', null)->has('displays', 1))
        ->assertDontSee($token);
});

it('membuka display tanpa login, dan menolak token yang dicabut seketika', function () {
    [$display, $token] = issueDisplay($this->tenant);

    displayPage($this, $this->tenant, $token)->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Display/Show')->where('clinic', $this->tenant->name));

    $this->actingAs($this->adminOf($this->tenant))
        ->post($this->tenantUrl($this->tenant, "/settings/displays/{$display->id}/revoke"))
        ->assertSessionHas('success');

    $this->freshProcess();
    displayPage($this, $this->tenant, $token)->assertNotFound()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Display/Unavailable'));

    $this->tenant->run(fn () => expect(AuditLog::where('auditable_type', (new QueueDisplay)->getMorphClass())->where('event', AuditEvent::Updated)->count())->toBe(1));
});

it('menolak token yang tidak dikenal atau berbentuk salah', function (string $token) {
    displayPage($this, $this->tenant, $token)->assertNotFound();
})->with([
    'tidak dikenal' => [str_repeat('a', 48)],
    'terlalu pendek' => ['abc123'],
]);

it('hanya admin klinik yang mengelola display', function (string $role) {
    [$display, $token] = issueDisplay($this->tenant);
    $user = $this->createTenantUser($this->tenant, $role);

    $this->actingAs($user)->get($this->tenantUrl($this->tenant, '/settings/displays'))->assertForbidden();
    $this->actingAs($user)->post($this->tenantUrl($this->tenant, '/settings/displays'), ['name' => 'X'])->assertForbidden();
    $this->actingAs($user)->post($this->tenantUrl($this->tenant, "/settings/displays/{$display->id}/revoke"))->assertForbidden();

    $this->tenant->run(fn () => expect(QueueDisplay::count())->toBe(1)->and(QueueDisplay::sole()->revoked_at)->toBeNull());
})->with(['registrar', 'nurse', 'practitioner']);

it('berhenti menampilkan antrian bila klinik ditangguhkan', function () {
    [, $token] = issueDisplay($this->tenant);
    $this->tenant->update(['status' => TenantStatus::Suspended]);

    displayPage($this, $this->tenant, $token)
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Errors/TenantSuspended'));
});

it('membatasi laju permintaan per display', function () {
    [, $token] = issueDisplay($this->tenant);

    foreach (range(1, 60) as $_) {
        displayPage($this, $this->tenant, $token)->assertOk();
    }

    displayPage($this, $this->tenant, $token)->assertTooManyRequests();
});

// ─── Isi layar ───────────────────────────────────────────────────────────

it('menampilkan nomor sekarang dan berikutnya per poli dalam urutan panggil', function () {
    ticketFor($this->tenant);                                        // A-001
    ticketFor($this->tenant);                                        // A-002
    ticketFor($this->tenant, priority: QueuePriority::Elderly);      // A-003
    ticketFor($this->tenant);                                        // A-004
    ticketFor($this->tenant, 'GIGI');                                // G-001
    callNextAt($this->tenant);                                       // A-003 (lansia)
    ticketFor($this->tenant, priority: QueuePriority::Emergency);    // A-005, menunggu, didahulukan
    [, $token] = issueDisplay($this->tenant, ['UMUM', 'GIGI']);

    displayPage($this, $this->tenant, $token)
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->has('board.polyclinics', 2)
            ->where('board.polyclinics.0.name', 'Poli Gigi')
            ->where('board.polyclinics.0.current', null)
            ->where('board.polyclinics.0.next', ['G-001'])
            ->where('board.polyclinics.1.name', 'Poli Umum')
            ->where('board.polyclinics.1.current', ['displayCode' => 'A-003', 'status' => 'called'])
            ->where('board.polyclinics.1.next', ['A-005', 'A-001', 'A-002', 'A-004']));
});

it('hanya menampilkan poli yang dipilih untuk display itu', function () {
    ticketFor($this->tenant, 'GIGI');
    [, $token] = issueDisplay($this->tenant, ['UMUM']);

    displayPage($this, $this->tenant, $token)
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->has('board.polyclinics', 1)
            ->where('board.polyclinics.0.name', 'Poli Umum'));
});

it('tidak pernah mengirim nama pasien, nomor RM, atau jenis prioritas ke layar ruang tunggu', function () {
    $entry = ticketFor($this->tenant, priority: QueuePriority::Pregnant, patient: ['name' => 'Siti Aminah']);
    ticketFor($this->tenant, patient: ['name' => 'Budi Santoso']);
    callNextAt($this->tenant);
    [, $token] = issueDisplay($this->tenant);
    $mrn = $this->tenant->run(fn () => $entry->patient->medical_record_number);

    $html = displayPage($this, $this->tenant, $token)->assertOk()->getContent();

    expect($html)->toContain('A-001')
        ->not->toContain('Siti Aminah')
        ->not->toContain('Budi Santoso')
        ->not->toContain($mrn)
        ->not->toContain($entry->patient_id)
        ->not->toContain('pregnant')
        ->not->toContain('Ibu hamil');
});

it('mengumumkan panggilan baru dan panggil ulang, bukan panggilan lama', function () {
    $this->travelTo('2026-06-10 08:00:00');
    $entry = ticketFor($this->tenant);
    ticketFor($this->tenant);
    [, $token] = issueDisplay($this->tenant);

    callNextAt($this->tenant);
    $announcements = fn () => displayPage($this, $this->tenant, $token)->viewData('page')['props']['board']['announcements'];

    $first = $announcements();
    expect($first)->toHaveCount(1)
        ->and($first[0])->toMatchArray(['key' => "{$entry->id}:1", 'displayCode' => 'A-001', 'polyclinic' => 'Poli Umum']);

    // Panggil ulang → kunci baru → diumumkan lagi.
    $this->travel(30)->seconds();
    $this->tenant->run(fn () => $entry->fresh()->recall());
    expect($announcements()[0]['key'])->toBe("{$entry->id}:2");

    // Lebih dari 2 menit lalu: tidak diumumkan lagi oleh display yang baru tersambung.
    $this->travel(3)->minutes();
    expect($announcements())->toBe([]);

    // Pasien sudah masuk ruang periksa: tidak diumumkan.
    $this->tenant->run(fn () => $entry->fresh()->recall());
    $this->tenant->run(fn () => $entry->fresh()->transitionTo(QueueStatus::Serving));
    expect($announcements())->toBe([]);
});

it('mencatat kapan display terakhir aktif paling sering sekali per menit, tanpa jejak audit', function () {
    $this->travelTo('2026-06-10 08:00:00');
    [$display, $token] = issueDisplay($this->tenant);

    displayPage($this, $this->tenant, $token);
    $this->travel(30)->seconds();
    displayPage($this, $this->tenant, $token);
    $this->tenant->run(fn () => expect($display->fresh()->last_seen_at->toDateTimeString())->toBe('2026-06-10 08:00:00'));

    $this->travel(31)->seconds();
    displayPage($this, $this->tenant, $token);
    $this->tenant->run(fn () => expect($display->fresh()->last_seen_at->toDateTimeString())->toBe('2026-06-10 08:01:01'));

    $this->tenant->run(fn () => expect(AuditLog::where('auditable_type', (new QueueDisplay)->getMorphClass())->where('event', AuditEvent::Updated)->count())->toBe(0));
});

it('hanya menampilkan antrian hari ini menurut jam klinik', function () {
    $this->travelTo('2026-06-09 15:00:00 Asia/Makassar');
    ticketFor($this->tenant); // tertinggal kemarin, masih "menunggu"

    $this->travelTo('2026-06-10 08:00:00 Asia/Makassar');
    [, $token] = issueDisplay($this->tenant, ['UMUM']);

    displayPage($this, $this->tenant, $token)
        ->assertInertia(fn (AssertableInertia $p) => $p->where('board.polyclinics.0.next', []));
});
