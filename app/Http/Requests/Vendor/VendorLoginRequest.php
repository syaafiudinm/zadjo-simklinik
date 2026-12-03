<?php

declare(strict_types=1);

namespace App\Http\Requests\Vendor;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Login operator vendor. Sengaja kelas terpisah dari LoginRequest klinik:
 * guard, kunci throttle, dan tabel penggunanya berbeda, dan mencampurnya
 * lewat parameter membuka peluang login klinik diperiksa terhadap tabel
 * vendor atau sebaliknya.
 */
class VendorLoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::guard('vendor')->attempt($this->only('email', 'password'))) {
            RateLimiter::hit($this->throttleKey(), self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'email' => 'Email atau password tidak sesuai.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    private function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => "Terlalu banyak percobaan masuk. Coba lagi dalam {$seconds} detik.",
        ]);
    }

    /**
     * Ruang kunci sendiri (`vendor-login:`), supaya percobaan gagal di panel
     * vendor tidak pernah bertabrakan dengan throttle login klinik mana pun.
     */
    public function throttleKey(): string
    {
        return 'vendor-login:'
            .Str::transliterate(Str::lower($this->string('email')->toString()))
            .'|'.$this->ip();
    }
}
