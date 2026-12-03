<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\IdentityStatus;
use App\Enums\Sex;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pasien fiktif. NIK disusun dari tanggal lahir dan jenis kelaminnya sendiri
 * dengan kode wilayah Makassar (737101) dan nomor urut acak — strukturnya
 * valid, tetapi bukan NIK siapa pun yang dikenal.
 *
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    protected $model = Patient::class;

    public function definition(): array
    {
        $sex = fake()->randomElement(Sex::cases());
        $birthDate = fake()->dateTimeBetween('-80 years', '-1 year');

        return [
            'nik' => self::nikFor($birthDate, $sex, fake()->unique()->numberBetween(1, 9999)),
            'identity_status' => IdentityStatus::IhsPending,
            'name' => fake('id_ID')->name($sex === Sex::Male ? 'male' : 'female'),
            'birth_date' => $birthDate->format('Y-m-d'),
            'sex' => $sex,
            'mother_name' => fake('id_ID')->name('female'),
            'address' => fake('id_ID')->address(),
            'phone' => fake('id_ID')->phoneNumber(),
        ];
    }

    public function verified(?string $ihs = null): static
    {
        return $this->state(fn () => [
            'identity_status' => IdentityStatus::Verified,
            'ihs_number' => $ihs ?? 'P'.fake()->numerify('###########'),
        ]);
    }

    public function temporary(string $reason = 'Bayi baru lahir, belum punya NIK'): static
    {
        return $this->state(fn () => [
            'nik' => null,
            'identity_status' => IdentityStatus::Temporary,
            'temporary_reason' => $reason,
        ]);
    }

    public static function nikFor(\DateTimeInterface $birthDate, Sex $sex, int $serial): string
    {
        $day = (int) $birthDate->format('d') + ($sex === Sex::Female ? 40 : 0);

        return '737101'.sprintf('%02d', $day).$birthDate->format('my').sprintf('%04d', $serial);
    }
}
