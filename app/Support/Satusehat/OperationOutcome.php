<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Membaca pesan kesalahan dari respons SATUSEHAT.
 *
 * 4xx berbentuk `OperationOutcome` JSON (`issue[].details.text` atau
 * `issue[].diagnostics`); 5xx berupa teks biasa seperti "Gateway Timeout".
 */
final class OperationOutcome
{
    public static function detail(Response $response): ?string
    {
        $json = $response->json();

        if (is_array($json) && ($json['resourceType'] ?? null) === 'OperationOutcome') {
            $messages = collect($json['issue'] ?? [])
                ->map(fn ($issue) => is_array($issue)
                    ? ($issue['details']['text'] ?? $issue['diagnostics'] ?? $issue['code'] ?? null)
                    : null)
                ->filter()
                ->unique()
                ->values();

            return $messages->isEmpty() ? null : Str::limit($messages->implode('; '), 500);
        }

        $body = trim($response->body());

        return $body === '' ? null : Str::limit(strip_tags($body), 200);
    }
}
