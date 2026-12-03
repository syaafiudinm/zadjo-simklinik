<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\VendorUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Membuat akun operator panel vendor, atau mengganti password-nya.
 *
 * Tidak ada pendaftaran atau reset password lewat web untuk panel vendor:
 * siapa pun yang bisa menjalankan artisan di server memang sudah memegang
 * kunci yang lebih besar dari panel itu sendiri.
 */
class UpsertVendorUser extends Command
{
    protected $signature = 'vendor:user
        {email : Email operator}
        {--name= : Nama operator (wajib untuk akun baru)}';

    protected $description = 'Membuat akun operator panel vendor, atau mengganti password-nya kalau sudah ada.';

    public function handle(): int
    {
        $email = Str::lower((string) $this->argument('email'));
        $existing = VendorUser::where('email', $email)->first();
        $name = $this->option('name') ?? $existing?->name;

        if ($name === null || $name === '') {
            $name = (string) $this->ask('Nama operator');
        }

        $password = (string) $this->secret('Password (min. 10 karakter, huruf + angka)');
        $confirmation = (string) $this->secret('Ulangi password');

        $validator = Validator::make(
            ['email' => $email, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'confirmed', Password::defaults()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        VendorUser::updateOrCreate(['email' => $email], ['name' => $name, 'password' => $password]);

        $this->components->info($existing ? "Password operator {$email} diperbarui." : "Operator {$email} dibuat.");
        $this->line('  Panel: http://'.config('simklinik.vendor.domain').$this->port().'/login');

        return self::SUCCESS;
    }

    private function port(): string
    {
        $port = parse_url((string) config('app.url'), PHP_URL_PORT);

        return $port ? ":{$port}" : '';
    }
}
