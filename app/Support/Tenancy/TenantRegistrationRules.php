<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Tenant;
use App\Rules\TenantSlug;
use Illuminate\Validation\Rule;

/**
 * Aturan validasi pendaftaran klinik baru, dipakai bersama oleh
 * `tenant:create` dan form panel vendor. Satu sumber, supaya klinik yang
 * ditolak di satu jalur tidak bisa lolos lewat jalur lain.
 */
final class TenantRegistrationRules
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'slug' => [new TenantSlug, Rule::unique(Tenant::class, 'slug')],
            'name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email', 'max:255'],
            'admin_name' => ['nullable', 'string', 'max:255'],
            'plan' => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['slug.unique' => 'Slug [:input] sudah dipakai klinik lain.'];
    }
}
