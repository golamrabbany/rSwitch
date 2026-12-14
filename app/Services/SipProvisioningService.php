<?php

namespace App\Services;

use App\Models\SipAccount;
use App\Services\FreeSwitch\EslClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Keeps FreeSWITCH in step with sip_accounts.
 *
 * Under Asterisk every account was copied into the ps_* realtime tables. FreeSWITCH
 * instead asks the rSwitch engine for an account when a phone registers or calls
 * (mod_xml_curl -> python-services/call_control/fs_xml.py), reading sip_accounts
 * directly. So "provisioning" is now only telling FreeSWITCH to forget its cached
 * copy and reloading the ACL (the sip_ips list of IP-auth accounts).
 *
 * FreeSWITCH being down must never stop an account being saved: failures are
 * logged, as AMI failures were.
 */
class SipProvisioningService
{
    /**
     * Fallback codec when an account has no codec_allow. Each account's codecs are
     * served from sip_accounts.codec_allow (RG: ulaw,alaw,g729 on every account).
     */
    public const DEFAULT_CODEC = 'ulaw';

    // A username goes into an ESL command line; anything else could smuggle arguments.
    private const SAFE_USERNAME = '/^[A-Za-z0-9_.+-]{1,64}$/';

    public function __construct(private readonly EslClient $esl) {}

    /**
     * Make FreeSWITCH pick up a new or changed account.
     * Pass $skipReload=true when batching; call reloadSwitch() once at the end.
     */
    public function provision(SipAccount $sip, bool $skipReload = false): void
    {
        if (! $this->flushCache($sip)) {
            return;
        }
        // Always, not only for IP-auth accounts: one that just stopped being IP-auth
        // (or changed its allowed_ips) must leave the sip_ips ACL too.
        if (! $skipReload) {
            $this->reloadSwitch();
        }
    }

    /**
     * Remove an account: forget it, and drop any live registration so the phone
     * cannot keep calling on a stale one.
     */
    public function deprovision(SipAccount $sip, bool $skipReload = false): void
    {
        if (! $this->flushCache($sip)) {
            return;
        }
        $this->api("sofia profile internal flush_inbound_reg {$sip->username}@{$this->domain()} reboot");
        // Always, not only for IP-auth accounts: one that just stopped being IP-auth
        // (or changed its allowed_ips) must leave the sip_ips ACL too.
        if (! $skipReload) {
            $this->reloadSwitch();
        }
    }

    /**
     * After a bulk change of status or codecs on many accounts at once: one flush
     * of FreeSWITCH's whole user cache (each account is fetched again from the
     * engine on its next REGISTER or call), drop the live registrations of the
     * accounts that were switched off (only those actually registered), and one
     * ACL reload. Calls in progress are not touched.
     *
     * @param iterable<string> $deactivatedUsernames
     * @return int registrations dropped
     */
    public function syncBulk(iterable $deactivatedUsernames): int
    {
        $this->api('xml_flush_cache');

        $off = [];
        foreach ($deactivatedUsernames as $u) {
            if (preg_match(self::SAFE_USERNAME, (string) $u)) {
                $off[(string) $u] = true;
            }
        }
        $dropped = 0;
        if ($off) {
            try {
                $regs = json_decode($this->esl->api('show registrations as json'), true);
            } catch (\Throwable $e) {
                Log::warning("SipProvisioning: cannot list registrations - {$e->getMessage()}");
                $regs = null;
            }
            foreach ((array) ($regs['rows'] ?? []) as $row) {
                $user = (string) ($row['reg_user'] ?? '');
                if ($user !== '' && isset($off[$user])) {
                    $this->api("sofia profile internal flush_inbound_reg {$user}@{$this->domain()} reboot");
                    unset($off[$user]); // once per account, however many contacts
                    $dropped++;
                }
            }
        }

        $this->reloadSwitch();

        return $dropped;
    }

    /**
     * Reload FreeSWITCH's ACLs (the sip_ips list of IP-auth accounts and the trunk list).
     * Call once after a batch of skipReload provisions (was the Asterisk PJSIP reload).
     */
    public function reloadSwitch(): void
    {
        $this->api('reloadacl');
    }

    /**
     * Whether FreeSWITCH will serve this account: the same rule the engine's
     * directory applies (account and its user active).
     */
    public function isProvisioned(SipAccount $sip): bool
    {
        return $sip->status === 'active' && $sip->user?->status === 'active';
    }

    /**
     * Generate a secure random SIP password.
     */
    public static function generatePassword(int $length = 20): string
    {
        return Str::random($length);
    }

    private function flushCache(SipAccount $sip): bool
    {
        if (! preg_match(self::SAFE_USERNAME, (string) $sip->username)) {
            Log::warning('SipProvisioning: refusing to send unsafe username to FreeSWITCH', ['id' => $sip->id]);

            return false;
        }
        $this->api("xml_flush_cache id {$sip->username} {$this->domain()}");

        return true;
    }

    private function api(string $command): void
    {
        try {
            $this->esl->api($command);
        } catch (\Throwable $e) {
            Log::warning("SipProvisioning: FreeSWITCH '{$command}' failed - {$e->getMessage()}");
        }
    }

    private function domain(): string
    {
        return (string) config('freeswitch.domain', 'rswitch.local');
    }
}
