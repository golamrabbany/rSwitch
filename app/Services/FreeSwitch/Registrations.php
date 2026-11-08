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
            // Sofia's own table: `show registrations` keeps a phone after flush_inbound_reg.
            $xml = $this->esl->api('sofia xmlstatus profile internal reg');
        } catch (\Throwable $e) {
            Log::warning("Registrations: FreeSWITCH unreachable - {$e->getMessage()}");

            return [];
        }
        $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        if ($doc === false || ! isset($doc->registrations)) {
            return [];
        }

        $wanted = array_flip($usernames);
        $out = [];
        foreach ($doc->registrations->registration as $reg) {
            $user = explode('@', (string) $reg->user, 2)[0];
            if ($user !== '' && isset($wanted[$user])) {
                $out[$user] = ['ip' => (string) $reg->{'network-ip'}, 'status' => 'Avail'];
            }
        }

        return $out;
    }
}
