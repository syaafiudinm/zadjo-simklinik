<?php

declare(strict_types=1);

use App\Jobs\ProvisionTenant;
use App\Jobs\SendPasswordResetLink;
use App\Jobs\SendUserInvitation;
use App\Models\Polyclinic;
use App\Models\Tenant;
use App\Models\User;
use App\Support\QueueTimeoutGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Horizon;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Fixtures\Jobs\RecordCentralContext;
use Tests\Fixtures\Jobs\RenamePolyclinic;

/*
|--------------------------------------------------------------------------
| S1-08 — Antrian tenant-aware + Horizon
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    RenamePolyclinic::$ranIn = [];
    RecordCentralContext::$tenancyWasInitialized = null;
    $this->queueName = 'test-'.Str::lower(Str::random(10));
});

afterEach(function () {
    DB::connection(config('tenancy.database.central_connection'))
        ->table('failed_jobs')->where('queue', $this->queueName)->delete();
});

it('menolak men-dispatch job tenant dari konteks pusat', function () {
    $tenant = $this->createTenant('klinik-a');
    $umum = umumOf($tenant);

    expect(fn () => RenamePolyclinic::dispatch($umum, 'X'))
        ->toThrow(RuntimeException::class, 'harus di-dispatch dari dalam konteks tenant');

    $tenant->run(fn () => expect(Polyclinic::where('code', 'UMUM')->value('name'))->toBe('Poli Umum'));
});

it('memberi tag tenant pada setiap job yang di-dispatch dari dalam klinik', function () {
    $tenant = $this->createTenant('klinik-melati');
    $umum = umumOf($tenant);
    $queue = $this->queueName;

    $tenant->run(function () use ($umum, $queue) {
        RenamePolyclinic::dispatch($umum, 'X')->onConnection('redis')->onQueue($queue);
    });
    RecordCentralContext::dispatch()->onConnection('redis')->onQueue($queue);

    $payloads = collect(Redis::connection(config('queue.connections.redis.connection'))->lrange("queues:{$queue}", 0, -1))
        ->map(fn (string $raw) => json_decode($raw, true));

    $tenantJob = $payloads->firstWhere('displayName', RenamePolyclinic::class);
    $centralJob = $payloads->firstWhere('displayName', RecordCentralContext::class);

    expect($tenantJob['tags'])->toContain('tenant:klinik-melati')
        ->and($tenantJob['tenant_id'])->toBe($tenant->id)
        ->and(collect($centralJob['tags'] ?? [])->filter(fn ($tag) => str_starts_with($tag, 'tenant:')))->toBeEmpty()
        ->and($centralJob)->not->toHaveKey('tenant_id');
});

it('tidak menyimpan token undangan maupun reset password di payload antrian', function () {
    // Horizon menampilkan payload job. Token di payload berarti operator vendor
    // bisa mengambil alih akun klinik.
    Queue::fake();
    $tenant = $this->createTenant('klinik-melati');
    $admin = $this->adminOf($tenant);

    $this->post($this->tenantUrl($tenant, '/forgot-password'), ['email' => 'admin@klinik-melati.test']);
    $this->freshProcess();
    $this->post($this->tenantUrl($tenant, '/forgot-password'), ['email' => 'tidak.terdaftar@luar.test']);

    // Email terdaftar maupun tidak: perlakuan identik.
    Queue::assertPushed(SendPasswordResetLink::class, 2);

    $payloads = [
        ...Queue::pushed(SendPasswordResetLink::class)->map(fn ($job) => $tenant->run(fn () => serialize($job)))->all(),
        $tenant->run(fn () => serialize(new SendUserInvitation($admin))),
    ];

    foreach ($payloads as $payload) {
        // Token broker Laravel: 64 karakter heksadesimal.
        expect($payload)->not->toMatch('/[a-f0-9]{64}/');
    }
});

it('memasang retry_after bawaan lebih besar dari timeout job dan supervisor terlama', function () {
    // Nilai BAWAAN di config/queue.php, dibaca tanpa variabel lingkungan —
    // `.env` pengembang yang kebetulan benar tidak boleh menutupi bawaan yang salah.
    $key = 'REDIS_QUEUE_RETRY_AFTER';
    $saved = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
    putenv($key);
    unset($_ENV[$key], $_SERVER[$key]);

    try {
        $defaults = require config_path('queue.php');
    } finally {
        if ($saved[0] !== false) {
            putenv("{$key}={$saved[0]}");
        }
        if ($saved[1] !== null) {
            $_ENV[$key] = $saved[1];
        }
        if ($saved[2] !== null) {
            $_SERVER[$key] = $saved[2];
        }
    }

    expect(QueueTimeoutGuard::longestTimeout())->toBeLessThan($defaults['connections']['redis']['retry_after']);
});

it('menolak menjalankan worker kalau retry_after terkonfigurasi terlalu kecil', function () {
    config(['queue.connections.redis.retry_after' => 90]);

    expect(fn () => event(new CommandStarting('horizon', new ArrayInput([]), new NullOutput)))
        ->toThrow(RuntimeException::class, 'REDIS_QUEUE_RETRY_AFTER');

    // Perintah lain tidak terpengaruh.
    event(new CommandStarting('tenant:create', new ArrayInput([]), new NullOutput));

    config(['queue.connections.redis.retry_after' => 240]);
    event(new CommandStarting('horizon', new ArrayInput([]), new NullOutput));
});

it('menjalankan provisioning di antrian terpisah dari pekerjaan klinik', function () {
    expect((new ProvisionTenant('x'))->queue)->toBe('provisioning')
        ->and(collect(config('horizon.defaults'))->pluck('queue')->flatten()->all())
        ->toContain('provisioning', 'default');
});

// ─── Dashboard Horizon ───────────────────────────────────────────────────

function horizonUrl(): string
{
    return 'http://'.config('horizon.domain').'/'.config('horizon.path');
}

it('menutup dashboard Horizon untuk tamu dan mengarahkannya ke login vendor', function () {
    $this->get(horizonUrl())->assertRedirect($this->vendorUrl('/login'));

    $this->actingAs($this->createVendor(), 'vendor')
        ->get(horizonUrl())
        ->assertOk();
});

it('menutup dashboard Horizon untuk tamu juga di lingkungan lokal', function () {
    // Bawaan Horizon membuka dashboard tanpa syarat di lingkungan `local`.
    app()->detectEnvironment(fn () => 'local');

    $this->get(horizonUrl())->assertRedirect($this->vendorUrl('/login'));
});

it('menolak lewat gate Horizon kalau tidak ada operator vendor yang login', function () {
    // Lapis cadangan: kalau `auth:vendor` tercabut dari config/horizon.php,
    // gate tetap menolak, termasuk di lingkungan `local` — dan pengguna
    // klinik di guard `web` tidak pernah dihitung.
    app()->detectEnvironment(fn () => 'local');
    $vendor = $this->createVendor();
    $clinicUser = new User(['name' => 'Staf', 'email' => 'staf@klinik.test']);

    $bare = Request::create(horizonUrl());
    $clinic = Request::create(horizonUrl());
    $clinic->setUserResolver(fn (?string $guard = null) => $guard === 'vendor' ? null : $clinicUser);
    $operator = Request::create(horizonUrl());
    $operator->setUserResolver(fn (?string $guard = null) => $guard === 'vendor' ? $vendor : null);

    expect(Horizon::check($bare))->toBeFalse()
        ->and(Horizon::check($clinic))->toBeFalse()
        ->and(Horizon::check($operator))->toBeTrue();
});

it('tidak melayani Horizon dari subdomain klinik', function () {
    $tenant = $this->createTenant('klinik-melati');

    $this->actingAs($this->createVendor(), 'vendor')
        ->get($this->tenantUrl($tenant, '/'.config('horizon.path')))
        ->assertNotFound();
});
