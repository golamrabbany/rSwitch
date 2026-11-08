<?php

namespace App\Services\FreeSwitch;

use Illuminate\Support\Facades\Log;

/**
 * Which SIP accounts are registered right now, straight from FreeSWITCH.
 *
 * The SIP account pages ask the engine (/api/contacts/status) first; this is the
 * fallback when the engine is unreachable. It replaces the Asterisk-era
 * `sudo rswitch-asterisk-status contacts` shell call.
 */
class Registrations
{
    public function __construct(private readonly EslClient $esl) {}

    /**
     * @param  list<string>  $usernames
     * @return array<string, array{ip: string, status: string}>
     */
    public function forUsernames(array $usernames): array
    {
        if ($usernames === []) {
            return [];
        }
        try {
            $rows = json_decode($this->esl->api('show registrations as json'), true)['rows'] ?? [];
        } catch (\Throwable $e) {
            Log::warning("Registrations: FreeSWITCH unreachable - {$e->getMessage()}");

            return [];
        }
        if (! is_array($rows)) {
            return [];
        }

        $wanted = array_flip($usernames);
        $out = [];
        foreach ($rows as $row) {
            $user = $row['reg_user'] ?? null;
            if ($user !== null && isset($wanted[$user])) {
                $out[$user] = ['ip' => (string) ($row['network_ip'] ?? ''), 'status' => 'Avail'];
            }
        }

        return $out;
    }
}
