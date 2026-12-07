<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\IhsPendingReason;
use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Enums\TenantStatus;
use App\Exceptions\TenantContextMismatchException;
use App\Http\Requests\Auth\LoginRequest;
use App\Jobs\RetryPendingIhs;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueDisplay;
use App\Models\QueueEntry;
use App\Models\SatusehatPayloadArchive;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Queue\QueueTicketIssuer;
use App\Support\Satusehat\FakeSatusehat;
use App\Support\Satusehat\SatusehatClient;
use App\Support\Satusehat\SatusehatTokenProvider;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\Fixtures\Jobs\LookupPatientInSatusehat;
use Tests\Fixtures\Jobs\RecordCentralContext;
use Tests\Fixtures\Jobs\RenamePolyclinic;

/*
|--------------------------------------------------------------------------
| Suite isolasi tenant — S1-09
|--------------------------------------------------------------------------
|
| BERKAS INI ADALAH ASET PALING BERHARGA DI REPO.
|
| Satu tempat yang membuktikan bahwa data satu klinik tidak pernah terlihat,
| tertimpa, atau tersentuh dari klinik lain — atau dari konteks pusat. Suite
| ini dijalankan terpisah di CI sebagai gerbang wajib sebelum merge
| (`make test-isolation`, grup `isolation`).
|
| Aturannya: setiap kali ditemukan celah isolasi baru, tulis test-nya DI SINI
| dulu — pastikan test itu gagal — baru perbaiki kodenya.
|
| Tujuh butir pertama mengikuti Sprint 1 §S1-09. Butir 8 berisi celah yang
| pernah benar-benar ditemukan saat membangun sistem ini. Butir 9 menjaga
| batas antara klinik dan panel vendor (S1-10). Butir 10 menjaga SATUSEHAT
| dan data pasien (Sprint 2).
|
*/

uses()->group('isolation');

beforeEach(function () {
    RenamePolyclinic::$ranIn = [];
    RecordCentralContext::$tenancyWasInitialized = null;
    $this->queueName = 'test-'.Str::lower(Str::random(10));
});

afterEach(function () {
    DB::connection(config('tenancy.database.central_connection'))
        ->table('failed_jobs')->where('queue', $this->queueName)->delete();
});

// ─── 1. Data model tidak terlihat dari tenant lain ───────────────────
//
// Setiap klinik punya database dan user MySQL sendiri. Pertahanan lapis
// kedua — grant MySQL — tetap menahan kalau koneksi aplikasi salah konfigurasi.

it('tidak menampilkan baris tenant lain dari konteks tenant manapun', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $a->run(function () {
        User::factory()->create(['email' => 'perawat@klinik-a.test']);
    });

    $b->run(function () {
        User::factory()->create(['email' => 'perawat@klinik-b.test']);
        User::factory()->create(['email' => 'apoteker@klinik-b.test']);
    });

    // Setiap tenant sudah punya satu admin dari provisioning.
    $a->run(function () {
        expect(User::count())->toBe(2)
            ->and(User::where('email', 'perawat@klinik-b.test')->exists())->toBeFalse()
            ->and(User::where('email', 'admin@klinik-b.test')->exists())->toBeFalse();
    });

    $b->run(function () {
        expect(User::count())->toBe(3)
            ->and(User::where('email', 'perawat@klinik-a.test')->exists())->toBeFalse()
            ->and(User::where('email', 'admin@klinik-a.test')->exists())->toBeFalse();
    });
});

it('mengizinkan email yang sama di dua klinik berbeda', function () {
    // Konsekuensi langsung dari database-per-tenant: seorang dokter yang praktik
    // di dua klinik punya dua akun terpisah, dan tidak ada unique constraint
    // lintas klinik yang bisa menghalanginya.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $a->run(fn () => User::factory()->create(['email' => 'dr.aditya@contoh.test']));
    $b->run(fn () => User::factory()->create(['email' => 'dr.aditya@contoh.test']));

    $a->run(fn () => expect(User::where('email', 'dr.aditya@contoh.test')->count())->toBe(1));
    $b->run(fn () => expect(User::where('email', 'dr.aditya@contoh.test')->count())->toBe(1));
});

it('memberi setiap tenant database dan user MySQL fisik yang berbeda', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    expect($a->db_name)->not->toBe($b->db_name)
        ->and($a->db_username)->not->toBe($b->db_username)
        ->and(databaseExists($a->db_name))->toBeTrue()
        ->and(databaseExists($b->db_name))->toBeTrue();

    $a->run(fn () => expect(DB::selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS u'))
        ->db->toBe($a->db_name)
        ->u->toStartWith($a->db_username.'@'));
});

it('menolak user MySQL satu tenant membaca database tenant lain di level MySQL', function () {
    // Pertahanan lapis kedua. Kalau suatu hari koneksi aplikasi salah
    // dikonfigurasi, grant MySQL tetap menolak.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $port = config('database.connections.mysql.port');
    $host = config('database.connections.mysql.host');
    $pdo = new PDO("mysql:host={$host};port={$port}", $a->db_username, $a->db_password);

    expect((int) $pdo->query("SELECT COUNT(*) FROM `{$a->db_name}`.users")->fetchColumn())->toBe(1);

    expect(fn () => $pdo->query("SELECT COUNT(*) FROM `{$b->db_name}`.users"))
        ->toThrow(PDOException::class, 'denied');
});

// ─── 2. Sesi dan login tidak menyeberang ─────────────────────────────
//
// Kedua admin ber-id 1 di databasenya masing-masing — skenario di mana sesi
// yang bocor berarti masuk sebagai orang lain di klinik lain.

it('menolak kredensial tenant A di subdomain tenant B', function () {
    // Skrip demo sprint langkah 6.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    setPassword($a, 'admin@klinik-a.test', PASSWORD_A);

    $this->post($this->tenantUrl($b, '/login'), ['email' => 'admin@klinik-a.test', 'password' => PASSWORD_A])
        ->assertSessionHasErrors(['email' => 'Email atau password tidak sesuai.']);

    $this->assertGuest();
});

it('tidak menerima cookie sesi tenant A di subdomain tenant B', function () {
    // Skenario kebocoran klasik: kedua admin ber-id 1 di databasenya masing-
    // masing. Kalau sesi A diterima di B, "user id 1" akan di-resolve dari
    // database B — penyerang masuk sebagai admin klinik lain.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    setPassword($a, 'admin@klinik-a.test', PASSWORD_A);

    expect($this->adminOf($a)->id)->toBe($this->adminOf($b)->id);

    $cookie = loginVia($this, $a, 'admin@klinik-a.test', PASSWORD_A);

    // Kontrol positif: cookie yang sama di A memang membawa sesi yang valid.
    // Tanpa ini, test di bawah bisa lolos hanya karena cookie-nya rusak.
    asBrowser($this, $cookie)->get($this->tenantUrl($a, '/'))->assertOk();

    // Diperlakukan sebagai tamu biasa: diarahkan ke login klinik B.
    asBrowser($this, $cookie)->get($this->tenantUrl($b, '/'))
        ->assertRedirect($this->tenantUrl($b, '/login'));
    $this->assertGuest();

    // Regresi yang pernah terjadi: sesi asing ditolak 403, tapi halaman 403
    // tetap me-resolve user dari sesi itu dan mengirim identitas admin B ke
    // pemegang cookie A lewat props Inertia. Halaman apa pun yang tampil
    // tidak boleh memuat user.
    asBrowser($this, $cookie)->get($this->tenantUrl($b, '/login'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user', null));

    // Cookie curian itu kini hangus, juga di klinik asalnya.
    asBrowser($this, $cookie)->get($this->tenantUrl($a, '/'))
        ->assertRedirect($this->tenantUrl($a, '/login'));
});

// ─── 3. Cache tidak bertabrakan ──────────────────────────────────────
//
//

it('tidak menabrakkan kunci cache antar tenant', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $a->run(fn () => cache()->put('antrian-berikutnya', 'A-001', 60));
    $b->run(fn () => cache()->put('antrian-berikutnya', 'B-042', 60));

    $a->run(fn () => expect(cache()->get('antrian-berikutnya'))->toBe('A-001'));
    $b->run(fn () => expect(cache()->get('antrian-berikutnya'))->toBe('B-042'));

    // Dan konteks pusat tidak melihat keduanya.
    expect(cache()->get('antrian-berikutnya'))->toBeNull();
});

// ─── 4. Job dieksekusi di konteks tenant yang benar ──────────────────
//
// Risiko kritis di tabel risiko PRD: job SATUSEHAT klinik A yang berjalan
// dengan konteks — dan kredensial — klinik B.

it('menjalankan setiap job di database tenant pemiliknya, apa pun konteks terakhir worker', function () {
    // TEST KRITIS S1-08. Risiko kritis di tabel risiko PRD: job SATUSEHAT
    // klinik A yang berjalan dengan konteks klinik B.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $umumA = umumOf($a);
    $umumB = umumOf($b);

    // Jebakannya: id-nya sama di kedua database. Job yang berjalan di konteks
    // salah tidak gagal — ia diam-diam mengubah poli klinik lain.
    expect($umumA->id)->toBe($umumB->id);

    $queue = $this->queueName;
    $a->run(function () use ($umumA, $queue) {
        Context::add('request_id', 'req-klinik-a');
        RenamePolyclinic::dispatch($umumA, 'Poli Umum A (1)')->onConnection('redis')->onQueue($queue);
    });
    $b->run(function () use ($umumB, $queue) {
        RenamePolyclinic::dispatch($umumB, 'Poli Umum B')->onConnection('redis')->onQueue($queue);
    });
    $a->run(function () use ($umumA, $queue) {
        RenamePolyclinic::dispatch($umumA, 'Poli Umum A (2)')->onConnection('redis')->onQueue($queue);
    });
    Context::forget('request_id');
    RecordCentralContext::dispatch()->onConnection('redis')->onQueue($queue);

    // Worker yang "terakhir" bekerja untuk klinik B.
    tenancy()->initialize($b);

    runWorker($this);

    if (tenancy()->initialized) {
        tenancy()->end();
    }

    expect(failedJobs($queue))->toBeEmpty()
        ->and(RenamePolyclinic::$ranIn)->toBe(['klinik-a', 'klinik-b', 'klinik-a'])
        // Job pusat sesudahnya tidak mewarisi konteks tenant mana pun.
        ->and(RecordCentralContext::$tenancyWasInitialized)->toBeFalse();

    $a->run(function () {
        expect(Polyclinic::where('code', 'UMUM')->value('name'))->toBe('Poli Umum A (2)');

        $audit = AuditLog::where('event', AuditEvent::Updated)->where('auditable_type', Polyclinic::class)->orderBy('id')->get();
        expect($audit)->toHaveCount(2)
            ->and($audit->pluck('channel')->unique()->all())->toBe(['queue'])
            // Id request pemicu ikut terbawa ke worker lewat Context.
            ->and($audit->first()->request_id)->toBe('req-klinik-a');
    });

    $b->run(function () {
        expect(Polyclinic::where('code', 'UMUM')->value('name'))->toBe('Poli Umum B')
            ->and(AuditLog::where('event', AuditEvent::Updated)->where('auditable_type', Polyclinic::class)->count())->toBe(1);
    });
});

it('menggagalkan job tanpa efek samping kalau konteks worker tidak cocok dengan pemiliknya', function () {
    // Penjaga lapis terakhir: kalau inisialisasi tenancy di worker suatu hari
    // rusak, job berhenti keras alih-alih menulis ke database yang aktif.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $umumB = umumOf($b);
    $queue = $this->queueName;

    $b->run(function () use ($a, $umumB, $queue) {
        $job = new RenamePolyclinic($umumB, 'Dibajak');
        $job->tenantId = (string) $a->id;
        dispatch($job)->onConnection('redis')->onQueue($queue);
    });

    runWorker($this);

    expect(RenamePolyclinic::$ranIn)->toBe([])
        ->and(failedJobs($queue))->toHaveCount(1)
        ->and(failedJobs($queue)->first()->exception)->toContain(TenantContextMismatchException::class);

    $b->run(fn () => expect(Polyclinic::where('code', 'UMUM')->value('name'))->toBe('Poli Umum'));
});

// ─── 5. Berkas tersimpan di direktori terpisah ───────────────────────
//
//

it('menyimpan berkas unggahan di direktori terpisah per tenant', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    // Nama unik per run: berkas basi dari run yang terhenti — atau dari uji
    // mutasi yang mencabut isolasi berkas dan menulis ke storage pusat — tidak
    // boleh membuat test ini gagal atau, lebih buruk, lolos.
    $document = 'lampiran/hasil-lab-'.Str::lower(Str::random(10)).'.pdf';
    $logo = 'logo-'.Str::lower(Str::random(10)).'.png';

    try {
        [$uploaded, $physical] = $a->run(function () use ($document, $logo) {
            Storage::disk('local')->put($document, 'hasil lab milik klinik A');
            Storage::disk('public')->put($logo, 'logo klinik A');
            $path = UploadedFile::fake()->create('rontgen-thorax.pdf', 12)->store('lampiran');

            return [$path, Storage::disk('local')->path($document)];
        });

        $a->run(fn () => expect(Storage::disk('local')->exists($uploaded))->toBeTrue()
            ->and(Storage::disk('local')->get($document))->toBe('hasil lab milik klinik A'));

        // Nama berkas sama persis — klinik B tetap tidak melihat apa pun.
        $b->run(fn () => expect(Storage::disk('local')->exists($document))->toBeFalse()
            ->and(Storage::disk('local')->exists($uploaded))->toBeFalse()
            ->and(Storage::disk('public')->exists($logo))->toBeFalse()
            ->and(Storage::disk('local')->allFiles())->toBeEmpty());

        // Konteks pusat juga tidak.
        expect(Storage::disk('local')->exists($document))->toBeFalse()
            ->and(Storage::disk('public')->exists($logo))->toBeFalse();

        // Dan secara fisik berkasnya berada di bawah direktori milik tenant A.
        expect($physical)->toContain(DIRECTORY_SEPARATOR.'tenant'.$a->id.DIRECTORY_SEPARATOR)
            ->and(file_exists($physical))->toBeTrue();
    } finally {
        foreach ([$a, $b] as $tenant) {
            File::deleteDirectory(storage_path('tenant'.$tenant->id));
        }

        // Kalau isolasi berkas rusak, berkas mendarat di storage pusat.
        Storage::disk('local')->delete([$document, $uploaded ?? '']);
        Storage::disk('public')->delete($logo);
    }
});

// ─── 6. Migrasi baru terpasang di semua tenant ───────────────────────
//
// Satu codebase melayani semua klinik. Tenant yang tertinggal di skema lama
// sementara kodenya baru adalah sumber error acak yang sulit dilacak.

/** Menulis migrasi tenant sementara ke direktori sendiri dan mendaftarkannya. */
function registerTemporaryTenantMigration(string $body): string
{
    $dir = sys_get_temp_dir().'/simklinik-migrasi-'.Str::lower(Str::random(8));
    File::ensureDirectoryExists($dir);
    File::put($dir.'/2099_01_01_000000_create_isolation_probe_table.php', "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n{$body}\n    }\n};\n");

    config(['tenancy.migration_parameters.--path' => [database_path('migrations/tenant'), $dir]]);

    return $dir;
}

it('memasang migrasi baru ke semua tenant, termasuk tenant yang dibuat sesudahnya', function () {
    $tenants = collect(['klinik-a', 'klinik-b', 'klinik-c'])->map(fn (string $slug) => $this->createTenant($slug));

    $dir = registerTemporaryTenantMigration(<<<'PHP'
        Schema::create('isolation_probe', function (Blueprint $table) {
            $table->id();
            $table->string('note');
        });
PHP);

    try {
        $this->artisan('tenants:migrate')->assertSuccessful();

        foreach ($tenants as $tenant) {
            // Menulis sebagai user RUNTIME: tabel baru langsung mendapat hak,
            // bukan hanya ada di skema.
            $tenant->run(function () use ($tenant) {
                DB::table('isolation_probe')->insert(['note' => $tenant->slug]);

                expect(DB::table('isolation_probe')->pluck('note')->all())->toBe([$tenant->slug]);
            });
        }

        // Tenant yang lahir setelah migrasi itu mendapat skema yang sama.
        $this->createTenant('klinik-baru')->run(fn () => expect(Schema::hasTable('isolation_probe'))->toBeTrue());

        // Migrasi tenant tidak pernah mendarat di database pusat.
        expect(Schema::connection(config('tenancy.database.central_connection'))->hasTable('isolation_probe'))->toBeFalse();
    } finally {
        File::deleteDirectory($dir);
    }
});

it('menghentikan migrasi massal dengan keras kalau satu tenant gagal', function () {
    // PRD §5.4 poin 1: migrasi yang gagal di tenant ke-30 meninggalkan tenant
    // itu di skema lama. Yang dijaga di sini: kegagalannya tidak pernah
    // tertelan. `tenants:migrate` melempar, proses deploy berhenti dengan kode
    // keluar bukan nol, dan menjalankan ulang setelah perbaikan menuntaskannya.
    $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $dir = registerTemporaryTenantMigration(<<<'PHP'
        if (tenant('slug') === 'klinik-b' && ! file_exists(__DIR__.'/perbaikan')) {
            throw new RuntimeException('migrasi-gagal-di-klinik-b');
        }

        Schema::create('isolation_probe', function (Blueprint $table) {
            $table->id();
        });
PHP);

    try {
        expect(fn () => Artisan::call('tenants:migrate'))->toThrow(RuntimeException::class, 'migrasi-gagal-di-klinik-b');
        $b->run(fn () => expect(Schema::hasTable('isolation_probe'))->toBeFalse());

        File::put($dir.'/perbaikan', '');
        $this->artisan('tenants:migrate')->assertSuccessful();

        foreach (Tenant::all() as $tenant) {
            $tenant->run(fn () => expect(Schema::hasTable('isolation_probe'))->toBeTrue());
        }
    } finally {
        File::deleteDirectory($dir);
    }
});

// ─── 7. Koneksi pusat tidak bisa menjangkau data klinis ──────────────
//
//

it('tidak bisa menjangkau tabel klinis lewat koneksi pusat', function () {
    // Koneksi pusat login sebagai user MySQL yang hanya berhak atas database
    // pusat. Nama tabel berkualifikasi (`db_klinik.users`) — cara paling mudah
    // melewati isolasi di level aplikasi — ditolak MySQL. Kode pusat, termasuk
    // panel vendor, secara struktural tidak bisa membaca rekam medis (PRD §4.2).
    //
    // Regresi yang pernah terjadi: koneksi pusat login sebagai root, dan test
    // sebelumnya hanya memeriksa bahwa tabel `users` tidak ada DI database
    // pusat — lolos, sementara `SELECT * FROM db_klinik.users` berhasil.
    $a = $this->createTenant('klinik-a');
    $central = DB::connection(config('tenancy.database.central_connection'));

    expectDenied(fn () => $central->select("SELECT email FROM `{$a->db_name}`.users"));
    expectDenied(fn () => $central->select("SELECT * FROM `{$a->db_name}`.audit_logs"));
    expectDenied(fn () => $central->statement("CREATE DATABASE `{$a->db_name}_curian`"));
    expectDenied(fn () => $central->select('SELECT user FROM mysql.user'));

    $visible = array_map(fn ($row) => array_values((array) $row)[0], $central->select('SHOW DATABASES'));

    expect($visible)->not->toContain($a->db_name)
        ->and($central->getSchemaBuilder()->hasTable('users'))->toBeFalse();
});

it('tidak pernah membuka koneksi tenant dengan kredensial admin server', function () {
    // Template koneksi tenant adalah `tenancy_admin`. Tenant yang kehilangan
    // kredensialnya tidak boleh diam-diam berjalan sebagai admin.
    $a = $this->createTenant('klinik-a');

    $a->run(fn () => expect(DB::selectOne('SELECT CURRENT_USER() AS u')->u)
        ->not->toStartWith(config('database.connections.tenancy_admin.username').'@'));

    $a->forceFill(['db_username' => null, 'db_password' => null])->saveQuietly();

    expect(fn () => tenancy()->initialize($a->fresh()))->toThrow(LogicException::class, 'tidak punya user MySQL sendiri');
});

it('mengembalikan konteks ke pusat setelah selesai menjalankan kode tenant', function () {
    // Sumber bug paling halus di aplikasi multi-tenant: konteks yang tertinggal.
    // Kode berikutnya mengira sedang di database pusat, padahal masih di tenant.
    $tenant = $this->createTenant('klinik-a');

    $tenant->run(fn () => expect(tenancy()->initialized)->toBeTrue());

    expect(tenancy()->initialized)->toBeFalse()
        ->and(Tenant::count())->toBe(1);
});

// ─── 8. Celah yang pernah ditemukan ──────────────────────────────────
//
// Setiap test di bawah pernah gagal terhadap kode sungguhan sebelum celahnya
// ditutup. Jangan dihapus walaupun terlihat tumpang tindih dengan butir di atas.

it('mengunci login setelah percobaan gagal berulang tanpa mengunci klinik lain', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->createTenantUser($a, 'registrar', ['email' => 'rina@contoh.test', 'password' => PASSWORD_A]);
    $this->createTenantUser($b, 'registrar', ['email' => 'rina@contoh.test', 'password' => PASSWORD_B]);

    foreach (range(1, LoginRequest::MAX_ATTEMPTS) as $_) {
        $this->freshProcess();
        $this->post($this->tenantUrl($a, '/login'), ['email' => 'rina@contoh.test', 'password' => 'salah-tebak-1']);
    }

    $this->freshProcess();
    $locked = $this->post($this->tenantUrl($a, '/login'), ['email' => 'rina@contoh.test', 'password' => PASSWORD_A]);
    $locked->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->toContain('Terlalu banyak percobaan');
    $this->assertGuest();

    // RateLimiter tidak melewati tag cache tenant; kunci throttle memuat id
    // tenant secara eksplisit. Tanpanya klinik B ikut terkunci.
    $this->freshProcess();
    $this->post($this->tenantUrl($b, '/login'), ['email' => 'rina@contoh.test', 'password' => PASSWORD_B])
        ->assertRedirect($this->tenantUrl($b, '/'))
        ->assertSessionHasNoErrors();
    $this->assertAuthenticated();
});

it('tidak menyajikan cache permission satu klinik untuk klinik lain', function () {
    // spatie/laravel-permission mengambil store cache lewat CacheManager::store(),
    // yang TIDAK melewati tag tenant. Kedua klinik menyemai role dengan urutan
    // sama, jadi `registrar` ber-id sama di keduanya — kalau cache bocor, klinik
    // B membaca peta permission milik A tanpa error apa pun.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $registrarA = $this->createTenantUser($a, 'registrar');
    $registrarB = $this->createTenantUser($b, 'registrar');

    // Klinik A memutuskan petugas pendaftarannya boleh melihat laporan.
    $a->run(function () use ($registrarA) {
        Role::findByName('registrar')->givePermissionTo('report.view');
        expect(User::find($registrarA->id)->can('report.view'))->toBeTrue();
    });

    $b->run(fn () => expect(User::find($registrarB->id)->can('report.view'))->toBeFalse());
    $a->run(fn () => expect(User::find($registrarA->id)->can('report.view'))->toBeTrue());
    $b->run(fn () => expect(User::find($registrarB->id)->can('report.view'))->toBeFalse());
});

it('menyimpan role kustom hanya di klinik yang membuatnya', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $a->run(fn () => Role::create(['name' => 'bidan_koordinator']));

    $a->run(fn () => expect(Role::where('name', 'bidan_koordinator')->exists())->toBeTrue());
    $b->run(fn () => expect(Role::where('name', 'bidan_koordinator')->exists())->toBeFalse());
});

it('membuat tiga tenant berturut-turut yang semuanya berfungsi dan terisolasi', function () {
    $tenants = collect(['klinik-a', 'klinik-b', 'klinik-c'])
        ->map(fn (string $slug) => $this->createTenant($slug));

    foreach ($tenants as $tenant) {
        // Satu proses, tiga tenant: persis kondisi di mana singleton yang
        // terlanjur dibuat untuk tenant sebelumnya (broker password, cache
        // permission) menulis ke database yang salah.
        $tenant->run(function () use ($tenant) {
            expect(User::pluck('email')->all())->toBe(["admin@{$tenant->slug}.test"])
                ->and(DB::table('user_invitation_tokens')->pluck('email')->all())->toBe(["admin@{$tenant->slug}.test"])
                ->and(User::first()->hasRole('clinic_admin'))->toBeTrue();
        });

        $this->actingAs($this->adminOf($tenant))
            ->get($this->tenantUrl($tenant))
            ->assertOk();

        $this->freshProcess();
    }

    expect($tenants->pluck('db_username')->unique())->toHaveCount(3)
        ->and($tenants->pluck('db_name')->unique())->toHaveCount(3);
});

it('menyimpan jejak audit di database klinik masing-masing', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $this->actingAs($this->createTenantUser($a, 'registrar'))->get($this->tenantUrl($a, '/users'));

    expect(auditOf($a, AuditEvent::AccessDenied))->toHaveCount(1)
        ->and(auditOf($b, AuditEvent::AccessDenied))->toHaveCount(0)
        ->and(auditOf($b)->pluck('auditable_label')->implode(' '))->not->toContain('klinik-a');
});

// ─── 9. Panel vendor tidak menembus batas klinik ─────────────────────
//
// Panel vendor hidup di host admin, memakai guard dan tabel pengguna sendiri
// di database pusat. Sesi tidak boleh menyeberang ke arah mana pun, dan
// tindakan vendor atas satu klinik tidak boleh menyentuh klinik lain.

it('tidak menerima cookie sesi panel vendor di subdomain klinik', function () {
    $a = $this->createTenant('klinik-a');
    $this->createVendor();

    $cookie = loginVendorVia($this);

    // Kontrol positif: cookie ini memang sesi vendor yang valid.
    asBrowser($this, $cookie)->get($this->vendorUrl('/tenants'))->assertOk();

    asBrowser($this, $cookie)->get($this->tenantUrl($a, '/'))
        ->assertRedirect($this->tenantUrl($a, '/login'));
    $this->assertGuest('web');

    // Sesinya dibakar ScopeSessionToTenant (pemilik `central` ≠ klinik A),
    // jadi cookie curian itu juga hangus di panel vendor.
    asBrowser($this, $cookie)->get($this->vendorUrl('/tenants'))
        ->assertRedirect($this->vendorUrl('/login'));
    $this->assertGuest('vendor');
});

it('tidak menerima cookie sesi klinik di panel vendor, Horizon, maupun landing page', function () {
    $a = $this->createTenant('klinik-a');
    setPassword($a, 'admin@klinik-a.test', PASSWORD_A);

    $cookie = loginVia($this, $a, 'admin@klinik-a.test', PASSWORD_A);
    asBrowser($this, $cookie)->get($this->tenantUrl($a, '/'))->assertOk();

    // Landing page tidak punya penjaga sesi sendiri. Guard `web` tidak boleh
    // di-resolve di sana: ia akan mencari tabel `users` di database pusat.
    asBrowser($this, $cookie)->get($this->centralUrl())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user', null)->where('vendor', null));

    // Kontrol positif: sesi klinik itu memang ada di store sebelum dibawa ke panel.
    $sessionId = CookieValuePrefix::remove(decrypt($cookie, false));
    $store = fn () => app('session')->driver()->getHandler()->read($sessionId);
    expect($store())->not->toBe('');

    asBrowser($this, $cookie)->get($this->vendorUrl('/tenants'))
        ->assertRedirect($this->vendorUrl('/login'));
    $this->assertGuest('vendor');

    // Dibakar ScopeSessionToCentral — isinya dihapus dari store, bukan
    // sekadar ditandai ulang — sehingga kembali ke klinik pun sudah tamu.
    expect($store())->toBe('');
    asBrowser($this, $cookie)->get($this->tenantUrl($a, '/'))
        ->assertRedirect($this->tenantUrl($a, '/login'));

    $fresh = loginVia($this, $a, 'admin@klinik-a.test', PASSWORD_A);
    asBrowser($this, $fresh)->get('http://'.config('horizon.domain').'/'.config('horizon.path'))
        ->assertRedirect($this->vendorUrl('/login'));
});

it('mengubah status satu klinik dari panel vendor tanpa menyentuh klinik lain', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->actingAs($this->createVendor(), 'vendor');

    $this->put($this->vendorUrl('/tenants/klinik-a/status'), [
        'status' => 'suspended',
        'reason' => 'Uji isolasi perubahan status.',
    ])->assertSessionHasNoErrors();

    expect($a->fresh()->status)->toBe(TenantStatus::Suspended)
        ->and($b->fresh()->status)->toBe(TenantStatus::Active);

    $this->freshProcess();
    $this->actingAs($this->adminOf($b))->get($this->tenantUrl($b))->assertOk();

    $this->freshProcess();
    $this->actingAs($this->adminOf($a))->get($this->tenantUrl($a))->assertForbidden();
});

it('hanya menyentuh database pusat saat melayani panel vendor', function () {
    $this->createTenant('klinik-a');
    $this->createTenant('klinik-b');
    $this->actingAs($this->createVendor(), 'vendor');

    $connections = [];
    DB::listen(function ($query) use (&$connections) {
        $connections[] = $query->connectionName;
    });

    $this->get($this->vendorUrl('/tenants'))->assertOk();
    $this->get($this->vendorUrl('/tenants/klinik-a'))->assertOk();
    $this->put($this->vendorUrl('/tenants/klinik-a/status'), [
        'status' => 'read_only',
        'reason' => 'Uji koneksi panel vendor.',
    ])->assertSessionHasNoErrors();

    // Tidak satu pun query lewat koneksi tenant atau admin server, dan
    // tenancy tidak pernah diinisialisasi.
    expect(array_values(array_unique($connections)))->toBe([config('tenancy.database.central_connection')])
        ->and(tenancy()->initialized)->toBeFalse();
});

// ─── 10. SATUSEHAT & pasien ──────────────────────────────────────────
//
// Risiko kritis PRD §12: data pasien klinik A terkirim dengan kredensial —
// dan atas nama organisasi — klinik B. Kredensial hidup di database pusat
// (satu tabel untuk semua klinik), jadi tidak ada pemisahan fisik yang
// menolong di sini: yang menjaga adalah relasi tenant aktif, kunci cache
// token, dan penjaga konteks di klien.
//
// Peta S2-10 → test di bagian ini:
//  1. token per klinik       — "kunci cache terpisah", "Client ID-nya sama"
//  2. worker Redis diselang  — "memakai kredensial dan token klinik pemilik
//                              job" (token, organization_id, Client ID per
//                              request), "Client ID-nya sama", "mencari ulang IHS"
//  3. arsip tak terjangkau   — "data Sprint 2 klinik lain", jumlah arsip per
//                              klinik di test worker
//  4. antrian & NIK          — "menomori antrian", "memisahkan pasien"
//  5. token display          — "token display"
//  6. kredensial tersembunyi — "tidak pernah menampilkan kredensial"
//
// Uji mutasi wajib: buang id tenant dari SatusehatTokenProvider::cacheKey()
// → "kunci cache terpisah" DAN "Client ID-nya sama" merah.

it('memakai kredensial dan token klinik pemilik job SATUSEHAT, apa pun konteks terakhir worker', function () {
    FakeSatusehat::register();
    LookupPatientInSatusehat::$results = [];

    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a);
    $this->connectSatusehat($b);

    $queue = $this->queueName;
    // Closure berblok, bukan arrow function: PendingDispatch baru men-dispatch
    // saat dihancurkan, dan arrow function membawanya keluar dari run().
    $dispatch = function (Tenant $tenant, string $nik) use ($queue): void {
        $tenant->run(function () use ($nik, $queue) {
            LookupPatientInSatusehat::dispatch($nik)->onConnection('redis')->onQueue($queue);
        });
    };
    $dispatch($a, '9271060312000001');
    $dispatch($b, '9204014804000002');
    $dispatch($a, '9104224509000003');

    // Payload job hanya membawa NIK dan identitas tenant — bukan kredensial atau token.
    $payloads = implode('', Redis::connection(config('queue.connections.redis.connection'))
        ->lrange('queues:'.$queue, 0, -1));
    expect($payloads)->not->toContain('rahasia-klinik')
        ->not->toContain('fake-')
        ->not->toContain('org-klinik');

    tenancy()->initialize($b);
    runWorker($this);
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    expect(failedJobs($queue))->toBeEmpty()
        ->and(array_column(LookupPatientInSatusehat::$results, 'tenant'))->toBe(['klinik-a', 'klinik-b', 'klinik-a'])
        // Rekam IHS yang benar untuk setiap NIK — bukan resource Patient lain
        // ber-NIK sama yang kebetulan muncul lebih dulu.
        ->and(array_column(LookupPatientInSatusehat::$results, 'ihs'))->toBe(['P02478375538', 'P03647103112', 'P00805884304']);

    // Setiap panggilan FHIR membawa token yang diterbitkan untuk client_id
    // klinik pemilik job.
    $fhirTokens = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/Patient'))
        ->map(fn ($pair) => $pair[0]->header('Authorization')[0])
        ->values()
        ->all();
    expect($fhirTokens)->toBe([
        'Bearer '.FakeSatusehat::tokenFor('client-klinik-a'),
        'Bearer '.FakeSatusehat::tokenFor('client-klinik-b'),
        'Bearer '.FakeSatusehat::tokenFor('client-klinik-a'),
    ]);

    // Request yang membawa organization_id (seperti Encounter kelak) memakai
    // organisasi DAN token klinik yang sama — tidak pernah organisasi A
    // dengan token B.
    $organizations = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/Organization/'))
        ->map(fn ($pair) => [basename(parse_url($pair[0]->url(), PHP_URL_PATH)), $pair[0]->header('Authorization')[0]])
        ->values()
        ->all();
    expect($organizations)->toBe([
        ['org-klinik-a', 'Bearer '.FakeSatusehat::tokenFor('client-klinik-a')],
        ['org-klinik-b', 'Bearer '.FakeSatusehat::tokenFor('client-klinik-b')],
        ['org-klinik-a', 'Bearer '.FakeSatusehat::tokenFor('client-klinik-a')],
    ]);

    // Permintaan token: satu per klinik (token A dipakai ulang dari cache),
    // masing-masing dengan Client ID dan Secret klinik itu sendiri.
    $tokenRequests = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/accesstoken'))
        ->map(fn ($pair) => [$pair[0]->data()['client_id'], $pair[0]->data()['client_secret']])
        ->values()
        ->all();
    expect($tokenRequests)->toBe([['client-klinik-a', 'rahasia-klinik-a'], ['client-klinik-b', 'rahasia-klinik-b']]);

    // Arsip tertulis di database klinik pemiliknya (pencarian + organisasi).
    $a->run(fn () => expect(SatusehatPayloadArchive::count())->toBe(4));
    $b->run(fn () => expect(SatusehatPayloadArchive::count())->toBe(2));

    FakeSatusehat::up();
});

it('tidak pernah memakai token klinik lain walau Client ID-nya sama, apa pun konteks terakhir worker', function () {
    // S2-10 butir 1–2. Kredensial sandbox sering dipakai bersama untuk demo:
    // Client ID sama, jadi sidik Client ID di kunci cache tidak memisahkan apa
    // pun — hanya id tenant yang memisahkan. Secret klinik B sudah dicabut:
    // job B harus GAGAL, bukan diam-diam menumpang token yang diterbitkan
    // untuk klinik A.
    FakeSatusehat::register();
    LookupPatientInSatusehat::$results = [];

    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a, ['client_id' => 'client-bersama']);
    $this->connectSatusehat($b, ['client_id' => 'client-bersama', 'client_secret' => 'rahasia-salah-klinik-b']);

    $queue = $this->queueName;
    $dispatch = function (Tenant $tenant, string $nik) use ($queue): void {
        $tenant->run(function () use ($nik, $queue) {
            LookupPatientInSatusehat::dispatch($nik)->onConnection('redis')->onQueue($queue);
        });
    };
    $dispatch($a, '9271060312000001');
    $dispatch($b, '9204014804000002');
    $dispatch($a, '9104224509000003');

    tenancy()->initialize($b);
    runWorker($this);
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    // A berhasil dua kali; B gagal karena secret-nya ditolak.
    expect(array_column(LookupPatientInSatusehat::$results, 'tenant'))->toBe(['klinik-a', 'klinik-a']);

    $failed = failedJobs($queue);
    expect($failed)->toHaveCount(1)
        ->and(json_decode($failed->first()->payload, true)['tenant_id'])->toBe($b->id)
        ->and($failed->first()->exception)->toContain('SATUSEHAT menolak Client ID atau Client Secret')
        // Pesan kegagalan (tampil di Horizon) tidak memuat secret mana pun.
        ->not->toContain('rahasia-salah-klinik-b')
        ->not->toContain('rahasia-klinik-a');

    // Tidak satu pun request FHIR atas nama klinik B.
    $fhir = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/fhir-r4/'));
    expect($fhir)->toHaveCount(4) // 2 job A × (pencarian + organisasi)
        ->and($fhir->map(fn ($pair) => $pair[0]->url())->filter(fn ($url) => str_contains($url, 'org-klinik-b')))->toBeEmpty();
    // Arsip B hanya mencatat percobaan yang ditolak — tanpa jawaban FHIR, tanpa secret.
    $b->run(function () {
        $archives = SatusehatPayloadArchive::all();
        expect($archives->whereNotNull('http_status')->where('http_status', '<', 400))->toBeEmpty()
            ->and(json_encode($archives->toArray()))->not->toContain('rahasia');
    });

    FakeSatusehat::up();
});

it('mencari ulang IHS hanya pasien klinik pemilik job, dengan kredensial klinik itu, apa pun konteks terakhir worker', function () {
    // "Selesai kalau" S2-08.
    FakeSatusehat::register();
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a);
    $this->connectSatusehat($b);

    $pending = fn (Tenant $tenant, string $nik, string $name) => $tenant->run(fn () => Patient::factory()->create([
        'nik' => $nik, 'name' => $name, 'ihs_pending_reason' => IhsPendingReason::NotFound,
    ]));
    $patientA = $pending($a, '9271060312000001', 'Ardianto Putra');
    $patientB = $pending($b, '9204014804000002', 'Claudia Sintia');

    $queue = $this->queueName;
    foreach ([$a, $b] as $tenant) {
        // Closure berblok: PendingDispatch men-dispatch saat dihancurkan.
        $tenant->run(function () use ($queue) {
            RetryPendingIhs::dispatch()->onConnection('redis')->onQueue($queue);
        });
    }

    tenancy()->initialize($b);
    runWorker($this);
    if (tenancy()->initialized) {
        tenancy()->end();
    }

    expect(failedJobs($queue))->toBeEmpty();

    // Setiap pencarian membawa NIK pasien klinik pemilik job dan token dari
    // client_id klinik itu — tidak ada NIK klinik B dengan token klinik A.
    $searches = collect(Http::recorded())
        ->filter(fn ($pair) => str_contains($pair[0]->url(), '/Patient'))
        ->map(fn ($pair) => [urldecode($pair[0]->url()), $pair[0]->header('Authorization')[0]])
        ->values();
    expect($searches)->toHaveCount(2)
        ->and($searches[0][0])->toContain('9271060312000001')
        ->and($searches[0][1])->toBe('Bearer '.FakeSatusehat::tokenFor('client-klinik-a'))
        ->and($searches[1][0])->toContain('9204014804000002')
        ->and($searches[1][1])->toBe('Bearer '.FakeSatusehat::tokenFor('client-klinik-b'));

    $a->run(function () use ($patientA) {
        expect($patientA->fresh()->ihs_number)->toBe('P02478375538')
            ->and(SatusehatPayloadArchive::count())->toBe(1);
    });
    $b->run(function () use ($patientB) {
        expect($patientB->fresh()->ihs_number)->toBe('P03647103112')
            ->and(SatusehatPayloadArchive::count())->toBe(1);
    });

    FakeSatusehat::up();
});

it('tidak membuka antrian klinik lain dengan token display', function () {
    // "Selesai kalau" S2-09.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    [, $tokenA] = $a->run(fn () => QueueDisplay::issue('TV A', null, User::firstOrFail()));
    [, $tokenB] = $b->run(fn () => QueueDisplay::issue('TV B', null, User::firstOrFail()));
    $a->run(fn () => app(QueueTicketIssuer::class)->issue(Patient::factory()->create(), Polyclinic::where('code', 'GIGI')->firstOrFail()));

    // Token klinik A di subdomain klinik B: dicari di database B, tidak ada.
    $this->get($this->tenantUrl($b, "/display/{$tokenA}"))
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $p) => $p->component('Display/Unavailable'));

    // Display B hanya melihat antrian B (kosong), walau klinik A punya G-001.
    $this->freshProcess();
    $this->get($this->tenantUrl($b, "/display/{$tokenB}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('board.polyclinics', fn ($polis) => collect($polis)->every(fn ($p) => $p['current'] === null && $p['next'] === [])));

    $this->freshProcess();
    $this->get($this->tenantUrl($a, "/display/{$tokenA}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('board.polyclinics', fn ($polis) => collect($polis)->firstWhere('name', 'Poli Gigi')['next'] === ['G-001']));
});

it('tidak bisa membaca data Sprint 2 klinik lain, baik dari klinik lain maupun dari pusat', function () {
    // S2-10 butir 3: arsip payload — dan setiap tabel klinis Sprint 2 — hanya
    // terbaca oleh user MySQL klinik pemiliknya.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $central = DB::connection(config('tenancy.database.central_connection'));

    $tables = ['patients', 'patient_consents', 'queue_entries', 'queue_displays', 'satusehat_payload_archives', 'sequences'];

    foreach ($tables as $table) {
        // MySQL juga menjawab "denied" untuk tabel yang tidak ada; pastikan ada.
        $a->run(fn () => expect(DB::getSchemaBuilder()->hasTable($table))->toBeTrue("{$table} tidak ada di klinik A"));

        expectDenied(fn () => $central->select("SELECT * FROM `{$a->db_name}`.`{$table}` LIMIT 1"));
        $b->run(fn () => expectDenied(fn () => DB::select("SELECT * FROM `{$a->db_name}`.`{$table}` LIMIT 1")));
    }
});

it('tidak pernah menampilkan kredensial maupun token SATUSEHAT di halaman, payload job, Horizon, atau arsip', function () {
    // S2-10 butir 6. Client ID, Secret, dan access token klinik dipakai
    // sungguhan di sini — diisi lewat layar, token diterbitkan lewat pencarian
    // NIK — lalu dicari di setiap tempat yang bisa dibaca manusia.
    FakeSatusehat::register();
    $a = $this->createTenant('klinik-a');
    $clientId = 'client-id-klinik-a-7f3c91';
    $secret = 'secret-klinik-a-9d2e44';
    $token = FakeSatusehat::tokenFor($clientId);
    $secrets = [$clientId, $secret, $token];

    $admin = $this->adminOf($a);
    $this->actingAs($admin)
        ->put($this->tenantUrl($a, '/settings/satusehat'), ['organization_id' => 'org-klinik-a', 'client_id' => $clientId, 'client_secret' => $secret])
        ->assertSessionHasNoErrors();

    $registrar = $this->createTenantUser($a, 'registrar');
    $this->freshProcess();
    $this->actingAs($registrar)
        ->postJson($this->tenantUrl($a, '/registration/lookup'), ['nik' => '9271060312000001'])
        ->assertOk();
    $patient = $a->run(fn () => Patient::factory()->create(['nik' => '9204014804000002', 'ihs_pending_reason' => IhsPendingReason::NotFound]));

    // Halaman (props Inertia ada di HTML halaman).
    $pages = [
        [$admin, ['/', '/users', '/audit-logs', '/settings/satusehat', '/settings/displays']],
        [$registrar, ['/', '/registration', '/patients', "/patients/{$patient->id}", '/queue']],
    ];
    foreach ($pages as [$user, $paths]) {
        foreach ($paths as $path) {
            $this->freshProcess();
            $html = $this->actingAs($user)->get($this->tenantUrl($a, $path))->assertOk()->getContent();
            foreach ($secrets as $needle) {
                expect(str_contains($html, $needle))->toBeFalse("{$path} memuat kredensial/token");
            }
        }
    }

    // Payload job di Redis — yang ditampilkan Horizon — lalu jejak Horizon
    // setelah job berjalan.
    $queue = $this->queueName;
    $a->run(function () use ($queue) {
        RetryPendingIhs::dispatch()->onConnection('redis')->onQueue($queue);
    });
    $payloads = implode('', Redis::connection(config('queue.connections.redis.connection'))->lrange('queues:'.$queue, 0, -1));
    expect($payloads)->toContain('RetryPendingIhs');

    runWorker($this);
    if (tenancy()->initialized) {
        tenancy()->end();
    }
    expect(failedJobs($queue))->toBeEmpty();

    $horizon = json_encode(app(Laravel\Horizon\Contracts\JobRepository::class)->getRecent()->all());
    expect($horizon)->toContain('RetryPendingIhs');

    // Arsip transport klinik: tanpa header, tanpa badan permintaan token.
    $archives = $a->run(fn () => json_encode(SatusehatPayloadArchive::all()->toArray()));
    expect($archives)->toContain('Patient');

    foreach ([$payloads, $horizon, $archives] as $where) {
        foreach ($secrets as $needle) {
            expect(str_contains($where, $needle))->toBeFalse();
        }
    }

    FakeSatusehat::up();
});

it('menyimpan token SATUSEHAT setiap klinik di kunci cache terpisah', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    // Client ID yang SAMA di dua klinik (mis. kredensial sandbox yang dipakai
    // bersama untuk demo) tetap tidak berbagi token: id tenant ada di kunci.
    $credentialA = $this->connectSatusehat($a, ['client_id' => 'client-bersama']);
    $credentialB = $this->connectSatusehat($b, ['client_id' => 'client-bersama']);

    expect(SatusehatTokenProvider::cacheKey($credentialA))->not->toBe(SatusehatTokenProvider::cacheKey($credentialB))
        ->and(SatusehatTokenProvider::cacheKey($credentialA))->toContain($a->id)
        ->and(SatusehatTokenProvider::cacheKey($credentialB))->toContain($b->id);
});

it('menampilkan dan mengubah hanya kredensial SATUSEHAT klinik sendiri', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a);
    $this->connectSatusehat($b);

    $response = $this->actingAs($this->adminOf($a))
        ->get($this->tenantUrl($a, '/settings/satusehat'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('credential.organizationId', 'org-klinik-a'));

    expect($response->getContent())->not->toContain('org-klinik-b')
        ->not->toContain('rahasia-klinik');

    $this->put($this->tenantUrl($a, '/settings/satusehat'), ['organization_id' => 'org-a-baru'])->assertSessionHasNoErrors();

    expect($a->satusehatCredential()->organization_id)->toBe('org-a-baru')
        ->and($b->satusehatCredential()->organization_id)->toBe('org-klinik-b');
});

it('tidak bisa membuat klien SATUSEHAT dari konteks pusat', function () {
    $this->connectSatusehat($this->createTenant('klinik-a'));

    expect(fn () => SatusehatClient::forCurrentTenant())->toThrow(LogicException::class, 'konteks klinik');
});

it('memisahkan pasien dan nomor rekam medis antar klinik', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    // NIK yang sama boleh terdaftar di dua klinik; nomor RM masing-masing
    // dimulai dari 1 — penghitungnya ada di database klinik sendiri.
    $nik = '7371011508900001';
    $rmA = $a->run(fn () => Patient::factory()->create(['nik' => $nik])->medical_record_number);
    $rmB = $b->run(fn () => Patient::factory()->create(['nik' => $nik])->medical_record_number);

    expect($rmA)->toBe($rmB)->toEndWith('-00001');

    $a->run(fn () => Patient::factory()->create());
    $a->run(fn () => expect(Patient::count())->toBe(2));
    $b->run(fn () => expect(Patient::count())->toBe(1));

    // Koneksi pusat tidak bisa membaca tabel pasien klinik mana pun.
    $central = DB::connection(config('tenancy.database.central_connection'));
    expectDenied(fn () => $central->select("SELECT nik FROM `{$a->db_name}`.patients"));
});

it('tidak menerima hasil pencarian NIK klinik A saat mendaftarkan pasien di klinik B', function () {
    // Kuitansi pencarian dienkripsi dengan APP_KEY, yang sama untuk semua
    // klinik. Tanpa id klinik di dalamnya, IHS yang dicari dengan kredensial
    // A bisa dipasang ke pasien B tanpa B pernah bertanya ke SATUSEHAT.
    FakeSatusehat::register();
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $this->connectSatusehat($a);
    $registrarA = $this->createTenantUser($a, 'registrar');
    $registrarB = $this->createTenantUser($b, 'registrar');
    $nik = (string) array_key_first(FakeSatusehat::SANDBOX_PATIENTS);

    $receipt = $this->actingAs($registrarA)
        ->postJson($this->tenantUrl($a, '/registration/lookup'), ['nik' => $nik])
        ->assertJson(['status' => 'found'])
        ->json('receipt');

    // Petugas B di browser B; hanya kuitansinya yang dibawa menyeberang.
    $this->freshProcess();
    $this->actingAs($registrarB)
        ->post($this->tenantUrl($b, '/registration'), [
            'has_nik' => true,
            'nik' => $nik,
            'lookup_receipt' => $receipt,
            'name' => FakeSatusehat::SANDBOX_PATIENTS[$nik]['name'],
            'birth_date' => '2000-12-03',
            'sex' => 'male',
            'consent_method' => 'initial',
            'consent_version' => config('simklinik.patient_consent.version'),
            'consent_given' => true,
        ])
        ->assertSessionHasErrors('nik');

    $b->run(fn () => expect(Patient::count())->toBe(0));
    $a->run(fn () => expect(Patient::count())->toBe(0));
});

it('tidak membuka maupun mengubah pasien klinik A lewat subdomain klinik B, walau id-nya diketahui', function () {
    // Id pasien UUID dan bisa bocor lewat URL yang dibagikan. Pengikatan
    // rute harus mencarinya di database klinik B — dan tidak menemukannya.
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');
    $patient = $a->run(fn () => Patient::factory()->create(['name' => 'Pasien Rahasia A']));
    $registrarB = $this->createTenantUser($b, 'registrar');

    $this->actingAs($registrarB);
    $this->get($this->tenantUrl($b, "/patients/{$patient->id}"))->assertNotFound();
    $this->get($this->tenantUrl($b, "/patients/{$patient->id}/edit"))->assertNotFound();
    $this->put($this->tenantUrl($b, "/patients/{$patient->id}"), [
        'nik' => $patient->nik, 'name' => 'Diubah dari B', 'birth_date' => '1990-01-01', 'sex' => 'male',
        'reason' => 'Mencoba mengubah pasien klinik lain.',
    ])->assertNotFound();

    $content = $this->get($this->tenantUrl($b, '/patients?q=Rahasia'))->assertOk()->getContent();
    expect($content)->not->toContain('Pasien Rahasia A');

    $a->run(fn () => expect(Patient::query()->sole()->name)->toBe('Pasien Rahasia A'));
    foreach ([$a, $b] as $tenant) {
        $tenant->run(fn () => expect(AuditLog::query()->whereIn('event', [AuditEvent::Viewed, AuditEvent::Amended])->count())->toBe(0));
    }
});

it('menomori antrian setiap klinik sendiri-sendiri dan menolak pasien klinik lain', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $issue = fn (Tenant $tenant) => $tenant->run(fn () => app(QueueTicketIssuer::class)
        ->issue(Patient::factory()->create(), Polyclinic::where('code', 'UMUM')->firstOrFail())->display_code);

    // Penghitung hidup di database klinik masing-masing.
    expect([$issue($a), $issue($a), $issue($b)])->toBe(['A-001', 'A-002', 'A-001']);

    // Id pasien dan poli klinik A dikirim ke klinik B: validasi `exists`
    // memeriksa database B, jadi ditolak sebelum penerbit nomor dipanggil.
    $patientA = $a->run(fn () => Patient::factory()->create());
    $poliA = $a->run(fn () => Polyclinic::where('code', 'UMUM')->firstOrFail());
    $registrarB = $this->createTenantUser($b, 'registrar');

    $this->actingAs($registrarB)
        ->post($this->tenantUrl($b, '/queue-entries'), ['patient_id' => $patientA->id, 'polyclinic_id' => $poliA->id, 'priority' => 'none'])
        ->assertSessionHasErrors('patient_id');

    $a->run(fn () => expect(QueueEntry::count())->toBe(2));
    $b->run(fn () => expect(QueueEntry::count())->toBe(1));
});

it('tidak bisa memanggil, mengubah, atau melihat antrian klinik lain dari layar antrian', function () {
    $a = $this->createTenant('klinik-a');
    $b = $this->createTenant('klinik-b');

    $entryA = $a->run(fn () => app(QueueTicketIssuer::class)
        ->issue(Patient::factory()->create(['name' => 'Pasien Klinik A']), Polyclinic::where('code', 'UMUM')->firstOrFail()));
    $nurseB = $this->createTenantUser($b, 'nurse');

    // Uuid antrian A tidak ada di database B.
    $this->actingAs($nurseB)
        ->post($this->tenantUrl($b, "/queue-entries/{$entryA->id}/transition"), ['to' => 'cancelled'])
        ->assertNotFound();
    $this->actingAs($nurseB)
        ->patch($this->tenantUrl($b, "/queue-entries/{$entryA->id}/priority"), ['priority' => 'emergency'])
        ->assertNotFound();

    // Id poli sama-sama 1 di kedua klinik; "panggil berikutnya" di B hanya
    // melihat antrian B, yang kosong.
    $this->actingAs($nurseB)
        ->post($this->tenantUrl($b, "/queue/{$entryA->polyclinic_id}/call-next"))
        ->assertSessionHas('error');
    $this->actingAs($nurseB)
        ->get($this->tenantUrl($b, '/queue'))
        ->assertOk()
        ->assertDontSee('Pasien Klinik A');

    $a->run(fn () => expect($entryA->fresh()->status)->toBe(QueueStatus::Waiting)
        ->and($entryA->fresh()->priority)->toBe(QueuePriority::None));
});
