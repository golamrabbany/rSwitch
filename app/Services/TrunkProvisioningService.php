<?php

namespace App\Services;

use App\Models\Trunk;
use App\Services\FreeSwitch\EslClient;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Keeps FreeSWITCH's trunks in step with the trunks table.
 *
 * An outgoing (or both-way) trunk becomes a Sofia gateway: one XML file in the
 * external profile's gateway directory, named like the old PJSIP endpoint
 * (trunk-{direction}-{id}) so route selection and CDR trunk ids are unchanged.
 * Incoming source IPs are not written anywhere: the engine serves them as the
 * "trunks" ACL from this table, so every change ends with reloadacl.
 */
class TrunkProvisioningService
{
    // Asterisk codec names -> FreeSWITCH names (codecs this build has).
    private const CODECS = ['ulaw' => 'PCMU', 'alaw' => 'PCMA', 'g729' => 'G729'];

    public function __construct(private readonly EslClient $esl) {}

    /**
     * Write every active trunk's gateway, remove gateways for trunks that are gone.
     */
    public function provisionAll(): void
    {
        $active = [];
        foreach (Trunk::where('status', 'active')->get() as $trunk) {
            $id = $this->trunkId($trunk);
            $existed = File::exists($this->path($id));
            $written = $this->writeGateway($trunk);
            if ($written === null) {
                continue; // incoming-only: no gateway
            }
            $active[] = $id;
            if ($written && $existed) {
                // rescan only loads NEW gateways: a changed one must be killed first.
                $this->api("sofia profile external killgw {$id}");
            }
        }

        foreach (File::glob($this->dir().'/trunk-*.xml') as $file) {
            $id = basename($file, '.xml');
            if (! in_array($id, $active, true)) {
                File::delete($file);
                $this->api("sofia profile external killgw {$id}");
                Log::info("Stale trunk gateway removed: {$id}");
            }
        }

        $this->api('sofia profile external rescan');
        $this->api('reloadacl');
    }

    /**
     * (Re)load one trunk in FreeSWITCH.
     */
    public function provision(Trunk $trunk): void
    {
        $id = $this->trunkId($trunk);
        if ($this->writeGateway($trunk)) {
            // killgw first so a changed gateway is re-read, not kept as-is by rescan.
            // An unchanged gateway is left alone: a call starting during killgw fails.
            $this->api("sofia profile external killgw {$id}");
            $this->api('sofia profile external rescan');
        }
        $this->api('reloadacl');
        Log::info("Trunk provisioned: {$trunk->name} ({$id})");
    }

    /**
     * Remove a trunk from FreeSWITCH.
     */
    public function deprovision(Trunk $trunk): void
    {
        $id = $this->trunkId($trunk);
        File::delete($this->path($id));
        $this->api("sofia profile external killgw {$id}");
        $this->api('reloadacl');
        Log::info("Trunk deprovisioned: {$id}");
    }

    /**
     * Whether FreeSWITCH has this trunk: active, and for outgoing trunks a gateway file.
     */
    public function isProvisioned(Trunk $trunk): bool
    {
        if ($trunk->status !== 'active') {
            return false;
        }

        return ! $this->isOutgoing($trunk) || File::exists($this->path($this->trunkId($trunk)));
    }

    /**
     * The gateway / old PJSIP endpoint name.
     */
    protected function trunkId(Trunk $trunk): string
    {
        return "trunk-{$trunk->direction}-{$trunk->id}";
    }

    /**
     * Write the gateway file for an outgoing trunk.
     * Returns true when the file changed, false when it already had this content
     * (e.g. only max_channels or the name changed), null for incoming-only trunks.
     */
    private function writeGateway(Trunk $trunk): ?bool
    {
        if (! $this->isOutgoing($trunk)) {
            File::delete($this->path($this->trunkId($trunk)));

            return null;
        }

        $hasAuth = filled($trunk->username) && filled($trunk->password);
        $params = [
            'proxy' => "{$trunk->host}:".($trunk->port ?: 5060),
            'register' => ($hasAuth && $trunk->register) ? 'true' : 'false',
            'caller-id-in-from' => 'true',
            // qualify_frequency was 0 under Asterisk: never ping (the carrier may ignore OPTIONS).
            'ping' => '0',
            'register-transport' => $trunk->transport ?: 'udp',
            'codec-prefs' => $this->codecs($trunk->codec_allow),
        ];
        if ($hasAuth) {
            $params['username'] = $trunk->username;
            $params['password'] = $trunk->password;
        }
        if (filled($trunk->from_domain)) {
            $params['from-domain'] = $trunk->from_domain;
        }

        $lines = [];
        foreach ($params as $name => $value) {
            $lines[] = sprintf('    <param name="%s" value="%s"/>', $name, $this->attr((string) $value));
        }
        $xml = "<include>\n  <gateway name=\"{$this->trunkId($trunk)}\">\n"
            .implode("\n", $lines)."\n  </gateway>\n</include>\n";

        // Atomic: FreeSWITCH may rescan at any moment and must never read half a file.
        File::ensureDirectoryExists($this->dir());
        $target = $this->path($this->trunkId($trunk));
        if (File::exists($target) && File::get($target) === $xml) {
            return false;
        }
        $tmp = $target.'.tmp';
        File::put($tmp, $xml);
        // Holds the trunk password: owner + group (FreeSWITCH) only.
        chmod($tmp, 0640);
        rename($tmp, $target);

        return true;
    }

    private function isOutgoing(Trunk $trunk): bool
    {
        return in_array($trunk->direction, ['outgoing', 'both'], true);
    }

    private function codecs(?string $allow): string
    {
        $names = [];
        foreach (explode(',', (string) $allow) as $codec) {
            $name = self::CODECS[strtolower(trim($codec))] ?? null;
            if ($name && ! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names ? implode(',', $names) : 'PCMU';
    }

    private function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function dir(): string
    {
        return rtrim((string) config('freeswitch.gateway_dir'), '/');
    }

    private function path(string $id): string
    {
        return "{$this->dir()}/{$id}.xml";
    }

    private function api(string $command): void
    {
        try {
            $this->esl->api($command);
        } catch (\Throwable $e) {
            Log::warning("TrunkProvisioning: FreeSWITCH '{$command}' failed - {$e->getMessage()}");
        }
    }
}
