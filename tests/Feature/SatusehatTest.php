<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Exceptions\SatusehatException;
use App\Models\AuditLog;
use App\Models\SatusehatPayloadArchive;
use App\Models\Tenant;
use App\Support\Satusehat\FakeSatusehat;
use App\Support\Satusehat\SatusehatClient;
use App\Support\Satusehat\SatusehatTokenProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-01 & S2-02 — Kredensial, token, dan klien SATUSEHAT
|--------------------------------------------------------------------------
|
| Semua tanpa jaringan: FakeSatusehat menjawab dengan bentuk respons yang
| terekam dari sandbox (docs/satusehat-sandbox.md). Bukti isolasi antar
| klinik ada di TenantIsolationTest butir 10.
|
*/

const SANDBOX_NIK = '9271060312000001';

beforeEach(function () {
    FakeSatusehat::register();
});

afterEach(function () {
    FakeSatusehat::up();
});

function tokenRequests(): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_ends_with(parse_url($pair[0]->url(), PHP_URL_PATH), '/accesstoken'))->count();
}

function lookup(Tenant $tenant, string $nik = SANDBOX_NIK)
{
    return $tenant->run(fn () => SatusehatClient::forCurrentTenant()->interactive()->searchPatientByNik($nik));
}

// ─── Token ───────────────────────────────────────────────────────────────

it('menyimpan token dan memakainya ulang sampai mendekati kedaluwarsa', function () {
    $tenant = $this->createTenant('klinik-melati');
    $credential = $this->connectSatusehat($tenant);

    lookup($tenant);
    lookup($tenant);

    expect(tokenRequests())->toBe(1)
        ->and(Cache::store()->get(SatusehatTokenProvider::cacheKey($credential))['token'])->toBe(FakeSatusehat::tokenFor('client-klinik-melati'));

    // expires_in "14399" (string, ±4 jam seperti sandbox) dikurangi margin 120 detik.
    $this->travel(14399 - 120 - 1)->seconds();
    lookup($tenant);
    expect(tokenRequests())->toBe(1);

    $this->travel(2)->seconds();
    lookup($tenant);

    expect(tokenRequests())->toBe(2);
});

it('tidak mengulang permintaan token selama jeda setelah kredensial ditolak', function () {
    // SATUSEHAT hanya mengizinkan satu percobaan per menit setelah gagal.
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant, ['client_secret' => 'secret-salah']);

    expect(fn () => lookup($tenant))->toThrow(SatusehatException::class, 'menolak Client ID atau Client Secret');
    expect(fn () => lookup($tenant))->toThrow(SatusehatException::class, 'satu percobaan per menit');
    expect(tokenRequests())->toBe(1);

    $this->travel(61)->seconds();
    expect(fn () => lookup($tenant))->toThrow(SatusehatException::class, 'menolak Client ID atau Client Secret');
    expect(tokenRequests())->toBe(2);
});

it('memperbarui token sekali saat SATUSEHAT menjawab 401', function () {
    $tenant = $this->createTenant('klinik-melati');
    $credential = $this->connectSatusehat($tenant);

    // Token di cache sudah dicabut di sisi SATUSEHAT.
    Cache::store()->put(SatusehatTokenProvider::cacheKey($credential), ['token' => 'token-yang-sudah-dicabut', 'expires_at' => now()->addHour()->getTimestamp()], 3600);

    expect(lookup($tenant)?->ihsNumber)->toBe('P02478375538')
        ->and(tokenRequests())->toBe(1);
});

// ─── Klien ───────────────────────────────────────────────────────────────

it('menemukan rekam IHS pasien uji sandbox walau bukan entri pertama, dengan nama tersamar', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);

    // Tiruan menaruh resource Patient ber-UUID (bukan rekam IHS) di depan,
    // seperti sandbox yang mengembalikan 2–12 resource untuk satu NIK.
    $patient = lookup($tenant);

    expect($patient->ihsNumber)->toBe('P02478375538')
        ->and($patient->maskedName)->toBe('Ar** Pu**')
        // Pencarian NIK tidak mengembalikan data ini (docs/satusehat-sandbox.md).
        ->and($patient->birthDate)->toBeNull()
        ->and($patient->gender)->toBeNull();

    expect(lookup($tenant, '7371011508900001'))->toBeNull();
});

it('mengarsipkan pencarian NIK tanpa badan respons dan dengan NIK tersamar', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);

    lookup($tenant);

    $tenant->run(function () {
        $archive = SatusehatPayloadArchive::sole();

        expect($archive->resource_type)->toBe('Patient')
            ->and($archive->outcome)->toBe('success')
            ->and($archive->http_status)->toBe(200)
            ->and($archive->url)->toBe('Patient?identifier=https://fhir.kemkes.go.id/id/nik|************0001')
            ->and($archive->response_body)->toBeNull()
            ->and($archive->response_summary)->toEqual(['total' => 2, 'ihs_records' => 1])
            ->and($archive->channel)->toBe('console');

        // Tidak ada token, NIK utuh, atau nama pasien di mana pun di baris arsip.
        $row = json_encode($archive->getAttributes());
        expect($row)->not->toContain(SANDBOX_NIK)
            ->not->toContain('Ardianto')
            ->not->toContain('fake-');
    });
});

it('menyerah cepat tanpa retry saat dipanggil petugas dan SATUSEHAT tidak terjangkau', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);
    FakeSatusehat::down();

    try {
        lookup($tenant);
        $this->fail('Seharusnya gagal.');
    } catch (SatusehatException $e) {
        expect($e->reason)->toBe(SatusehatException::UNREACHABLE)
            ->and($e->isTransient())->toBeTrue();
    }

    $tenant->run(fn () => expect(SatusehatPayloadArchive::sole()->outcome)->toBe('unreachable'));
});

it('mencoba ulang 5xx di job latar belakang, tetapi tidak 4xx', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);
    config([
        'satusehat.profiles.background.retries' => 2,
        // Host sendiri, supaya tidak dijawab FakeSatusehat yang terpasang di beforeEach.
        'satusehat.environments.staging.oauth_url' => 'https://retry.satusehat.test/oauth2/v1',
        'satusehat.environments.staging.fhir_url' => 'https://retry.satusehat.test/fhir-r4/v1',
    ]);

    $calls = 0;
    Http::fake([
        'retry.satusehat.test/oauth2/*' => Http::response(['access_token' => 'fake-x', 'expires_in' => '3599']),
        'retry.satusehat.test/fhir-r4/v1/Patient*' => function () use (&$calls) {
            $calls++;

            return $calls < 3
                ? Http::response('Gateway Timeout', 504)
                : Http::response(['resourceType' => 'Bundle', 'total' => 0, 'entry' => []]);
        },
        'retry.satusehat.test/fhir-r4/v1/Organization/*' => Http::response(['resourceType' => 'OperationOutcome', 'issue' => [['code' => 'invalid', 'details' => ['text' => 'ID tidak valid']]]], 400),
    ]);

    $tenant->run(function () use (&$calls) {
        $client = SatusehatClient::forCurrentTenant();

        expect($client->searchPatientByNik(SANDBOX_NIK))->toBeNull()
            ->and($calls)->toBe(3)
            ->and(SatusehatPayloadArchive::sole()->attempts)->toBe(3);

        expect(fn () => $client->read('Organization', 'x', 'Organisasi'))
            ->toThrow(SatusehatException::class, 'ID tidak valid');
    });

    expect(collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/Organization/'))->count())->toBe(1);
});

it('tidak menahan petugas lebih dari batas waktu walau SATUSEHAT lambat', function () {
    // Server HTTP lokal sungguhan yang menjawab token seketika, tetapi
    // menahan FHIR 10 detik. Bukan tiruan: batas waktunya ditegakkan klien HTTP.
    $port = 18000 + random_int(0, 999);
    $router = sys_get_temp_dir().'/satusehat-lambat-'.$port.'.php';
    file_put_contents($router, <<<'PHP'
        <?php
        if (str_contains($_SERVER['REQUEST_URI'], '/accesstoken')) {
            header('Content-Type: application/json');
            echo json_encode(['access_token' => 'lambat', 'expires_in' => '3599']);
            return;
        }
        sleep(10);
        echo '{}';
        PHP);

    $server = Process::start(['php', '-S', "127.0.0.1:{$port}", $router]);

    try {
        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }

        // FakeSatusehat hanya meniru host SATUSEHAT; 127.0.0.1 dipanggil sungguhan.
        config([
            'satusehat.environments.staging.oauth_url' => "http://127.0.0.1:{$port}/oauth2/v1",
            'satusehat.environments.staging.fhir_url' => "http://127.0.0.1:{$port}/fhir-r4/v1",
        ]);

        $tenant = $this->createTenant('klinik-melati');
        $this->connectSatusehat($tenant);

        $started = microtime(true);
        expect(fn () => lookup($tenant))->toThrow(SatusehatException::class, 'tidak dapat dihubungi');

        expect(microtime(true) - $started)->toBeLessThan(5.0);
    } finally {
        $server->stop(0);
        @unlink($router);
    }
});

it('menolak dipakai di konteks klinik lain tanpa mengirim atau mengarsipkan apa pun', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a);
    $this->connectSatusehat($b);

    $clientA = $a->run(fn () => SatusehatClient::forCurrentTenant());

    expect(fn () => $b->run(fn () => $clientA->searchPatientByNik(SANDBOX_NIK)))
        ->toThrow(LogicException::class, 'dipakai di konteks');

    expect(Http::recorded())->toBeEmpty();
    $a->run(fn () => expect(SatusehatPayloadArchive::count())->toBe(0));
    $b->run(fn () => expect(SatusehatPayloadArchive::count())->toBe(0));
});

it('memangkas arsip yang melewati masa retensi', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);

    lookup($tenant);
    $this->travel(91)->days();
    lookup($tenant);

    $this->artisan('satusehat:prune-archives')->assertSuccessful();

    $tenant->run(fn () => expect(SatusehatPayloadArchive::count())->toBe(1));
});

// ─── Pengaturan → SATUSEHAT ──────────────────────────────────────────────

it('menyimpan kredensial terenkripsi dan mencatatnya di jejak audit tanpa secret', function () {
    $tenant = $this->createTenant('klinik-melati');
    $admin = $this->adminOf($tenant);

    $this->actingAs($admin)
        ->put($this->tenantUrl($tenant, '/settings/satusehat'), [
            'organization_id' => '100026489',
            'client_id' => 'client-asli-1234',
            'client_secret' => 'secret-asli-sekali',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $credential = $tenant->satusehatCredential();
    expect($credential->client_secret)->toBe('secret-asli-sekali')
        ->and($credential->environment->value)->toBe('staging')
        ->and($credential->getRawOriginal('client_secret'))->not->toContain('secret-asli');

    $tenant->run(function () {
        $audit = AuditLog::where('event', AuditEvent::Created)->where('auditable_label', 'like', 'Kredensial SATUSEHAT%')->sole();
        expect($audit->new_values['client_secret'])->toBe('[disamarkan]')
            ->and(json_encode($audit->getAttributes()))->not->toContain('secret-asli');
    });
});

it('tidak pernah mengirim Client Secret ke browser', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant, ['client_id' => 'client-panjang-9876', 'client_secret' => 'jangan-sampai-bocor']);

    $response = $this->actingAs($this->adminOf($tenant))
        ->get($this->tenantUrl($tenant, '/settings/satusehat'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Satusehat')
            ->where('credential.clientIdMasked', '••••••••9876')
            ->where('credential.organizationId', 'org-klinik-melati'));

    expect($response->getContent())->not->toContain('jangan-sampai-bocor')
        ->not->toContain('client-panjang-9876');
});

it('mempertahankan secret lama saat field dikosongkan, dan membatalkan status terverifikasi', function () {
    $tenant = $this->createTenant('klinik-melati');
    $credential = $this->connectSatusehat($tenant);
    $credential->forceFill(['verified_at' => now()])->save();

    $this->actingAs($this->adminOf($tenant))
        ->put($this->tenantUrl($tenant, '/settings/satusehat'), [
            'organization_id' => 'org-baru',
            'client_id' => '',
            'client_secret' => '',
        ])->assertSessionHasNoErrors();

    $credential->refresh();
    expect($credential->organization_id)->toBe('org-baru')
        ->and($credential->client_secret)->toBe('rahasia-klinik-melati')
        ->and($credential->verified_at)->toBeNull();
});

it('menguji koneksi dengan pesan yang menjelaskan penyebabnya', function (array $attributes, bool $down, string $flash, string $message) {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant, $attributes);
    if ($down) {
        FakeSatusehat::down();
    }

    $this->actingAs($this->adminOf($tenant))
        ->from($this->tenantUrl($tenant, '/settings/satusehat'))
        ->post($this->tenantUrl($tenant, '/settings/satusehat/test'))
        ->assertSessionHas($flash, fn (string $text) => str_contains($text, $message));
})->with([
    'berhasil' => [[], false, 'success', 'Terhubung ke SATUSEHAT'],
    'secret salah' => [['client_secret' => 'ini-salah'], false, 'error', 'menolak Client ID atau Client Secret'],
    'organisasi salah' => [['organization_id' => 'tidak-ada-123'], false, 'error', 'Organization ID tidak-ada-123 tidak ditemukan'],
    'SATUSEHAT mati' => [[], true, 'error', 'tidak dapat dihubungi'],
]);

it('tidak mencabut status terverifikasi hanya karena SATUSEHAT sedang tidak terjangkau', function () {
    $tenant = $this->createTenant('klinik-melati');
    $credential = $this->connectSatusehat($tenant);
    $this->actingAs($this->adminOf($tenant))->post($this->tenantUrl($tenant, '/settings/satusehat/test'));
    expect($credential->refresh()->verified_at)->not->toBeNull();

    FakeSatusehat::down();
    $this->post($this->tenantUrl($tenant, '/settings/satusehat/test'));

    expect($credential->refresh()->verified_at)->not->toBeNull()
        ->and($credential->last_error)->toContain('tidak dapat dihubungi');
});

it('membatasi pengaturan SATUSEHAT untuk admin klinik', function () {
    $tenant = $this->createTenant('klinik-melati');
    $registrar = $this->createTenantUser($tenant, 'registrar');

    $this->actingAs($registrar)->get($this->tenantUrl($tenant, '/settings/satusehat'))->assertForbidden();
    $this->actingAs($registrar)
        ->put($this->tenantUrl($tenant, '/settings/satusehat'), ['organization_id' => 'x', 'client_id' => 'y', 'client_secret' => 'z'])
        ->assertForbidden();

    expect($tenant->satusehatCredential())->toBeNull();
});

// ─── Kredensial sandbox dari .env lokal ──────────────────────────────────

it('mengisi kredensial sandbox Klinik Melati dari .env hanya di lingkungan lokal', function () {
    $melati = $this->createTenant('klinik-melati');
    $anggrek = $this->createTenant('klinik-anggrek');
    config(['satusehat.local_credentials' => [
        'organization_id' => 'org-sandbox',
        'client_id' => 'client-sandbox',
        'client_secret' => 'secret-sandbox',
    ]]);

    // Di luar `local` tidak terjadi apa-apa.
    $this->seed(Database\Seeders\LocalSatusehatCredentialSeeder::class);
    expect($melati->satusehatCredential())->toBeNull();

    app()->detectEnvironment(fn () => 'local');
    $this->seed(Database\Seeders\LocalSatusehatCredentialSeeder::class);

    $credential = $melati->satusehatCredential();
    expect($credential->environment->value)->toBe('staging')
        ->and($credential->organization_id)->toBe('org-sandbox')
        ->and($credential->client_secret)->toBe('secret-sandbox')
        ->and($anggrek->satusehatCredential())->toBeNull();

    // Dijalankan ulang dengan secret baru: diperbarui, status verifikasi dibatalkan.
    $credential->forceFill(['verified_at' => now()])->save();
    config(['satusehat.local_credentials.client_secret' => 'secret-baru']);
    $this->seed(Database\Seeders\LocalSatusehatCredentialSeeder::class);

    expect($credential->refresh()->client_secret)->toBe('secret-baru')
        ->and($credential->verified_at)->toBeNull()
        ->and($melati->satusehatCredentials()->count())->toBe(1);
});

it('menandai hasil uji koneksi dan halaman pengaturan saat SATUSEHAT tiruan yang menjawab', function () {
    config(['satusehat.fake' => true]);
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);

    $this->actingAs($this->adminOf($tenant))
        ->get($this->tenantUrl($tenant, '/settings/satusehat'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('fakeMode', true));

    $this->post($this->tenantUrl($tenant, '/settings/satusehat/test'))
        ->assertSessionHas('success', fn (string $text) => str_starts_with($text, '[MODE TIRUAN'));
});

it('tidak pernah memilih salah satu kalau satu NIK punya lebih dari satu nomor IHS aktif', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($tenant);
    config([
        'satusehat.environments.staging.oauth_url' => 'https://ambigu.satusehat.test/oauth2/v1',
        'satusehat.environments.staging.fhir_url' => 'https://ambigu.satusehat.test/fhir-r4/v1',
    ]);

    $record = fn (string $ihs, ?bool $active = true) => ['resource' => array_filter([
        'resourceType' => 'Patient',
        'id' => $ihs,
        'active' => $active,
        'identifier' => [['system' => SatusehatClient::IHS_SYSTEM, 'value' => $ihs]],
        'name' => [['text' => 'Bu** Sa**']],
    ], fn ($value) => $value !== null)];

    Http::fake([
        'ambigu.satusehat.test/oauth2/*' => Http::response(['access_token' => 'fake-ambigu', 'expires_in' => '14399']),
        'ambigu.satusehat.test/fhir-r4/v1/Patient*' => Http::sequence()
            ->push(['resourceType' => 'Bundle', 'total' => 2, 'entry' => [$record('P11111111111'), $record('P22222222222')]])
            // Rekam IHS yang tidak aktif tidak dihitung.
            ->push(['resourceType' => 'Bundle', 'total' => 2, 'entry' => [$record('P11111111111', null), $record('P22222222222')]])
            ->push(['resourceType' => 'Bundle', 'total' => 1, 'entry' => [$record('P11111111111', false)]]),
    ]);

    try {
        lookup($tenant);
        $this->fail('Seharusnya ditolak sebagai ambigu.');
    } catch (SatusehatException $e) {
        expect($e->reason)->toBe(SatusehatException::AMBIGUOUS)
            ->and($e->getMessage())->toContain('P11111111111')
            ->and($e->getMessage())->toContain('P22222222222')
            ->and($e->isTransient())->toBeFalse();
    }

    expect(lookup($tenant)?->ihsNumber)->toBe('P22222222222')
        ->and(lookup($tenant))->toBeNull();
});
