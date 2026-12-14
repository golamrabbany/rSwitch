<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * Audio codecs FreeSWITCH negotiates: its SIP profiles and this build carry
 * PCMU, PCMA and G729 only (mod_bcg729). The engine (call_control/fs_xml.py)
 * and TrunkProvisioningService map these three names and drop any other, so
 * offering more in a form only stores codecs that are silently ignored.
 */
class SwitchCodecs
{
    public const SUPPORTED = [
        'ulaw' => 'G.711 μ-law',
        'alaw' => 'G.711 A-law',
        'g729' => 'G.729',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::SUPPORTED);
    }

    /** @return list<string> the supported codecs named in $csv, in SUPPORTED order */
    public static function filter(?string $csv): array
    {
        $given = array_map(fn ($c) => strtolower(trim($c)), explode(',', (string) $csv));

        return array_values(array_intersect(self::keys(), $given));
    }

    /** Codecs accounts may choose: the Default Codecs setting, limited to the switch's. */
    public static function available(): string
    {
        $codecs = self::filter((string) SystemSetting::get('default_codec_allow', implode(',', self::keys())));

        return implode(',', $codecs ?: self::keys());
    }
}
