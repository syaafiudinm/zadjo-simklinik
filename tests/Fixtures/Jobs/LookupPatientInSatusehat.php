<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Jobs\TenantAwareJob;
use App\Support\Satusehat\SatusehatClient;

/**
 * Job tenant tiruan yang memanggil SATUSEHAT atas nama klinik pemiliknya —
 * bentuk job retry IHS (S2-08) dan sinkron Encounter (Sprint 3).
 */
class LookupPatientInSatusehat extends TenantAwareJob
{
    /** @var list<array{tenant: string, ihs: string|null}> */
    public static array $results = [];

    public function __construct(public string $nik) {}

    public function handleForTenant(): void
    {
        $client = SatusehatClient::forCurrentTenant();
        $ihs = $client->searchPatientByNik($this->nik)?->ihsNumber;

        // Seperti Encounter kelak (Sprint 3): request yang membawa
        // organization_id klinik di path/badannya.
        $client->read('Organization', $client->credential()->organization_id, 'Organisasi klinik');

        static::$results[] = ['tenant' => (string) tenant('slug'), 'ihs' => $ihs];
    }
}
