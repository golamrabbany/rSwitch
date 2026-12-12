<?php

namespace App\Console\Commands;

use App\Models\KycApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * One-off: turn the KYC_API_* credentials from .env (the setup before API users existed) into an
 * API user, so the values already on the KYC server keep working. Prints no secret.
 */
class KycApiImportEnvClient extends Command
{
    protected $signature = 'kyc-api:import-env-client {name : Name of the API user, e.g. "KYC portal"}';

    protected $description = 'Create an API user from the KYC_API_* credentials in .env';

    public function handle(): int
    {
        $name = trim((string) $this->argument('name'));
        $hash = strtolower(trim((string) config('kyc_api.legacy.token_sha256')));
        $secret = (string) config('kyc_api.legacy.signing_secret');
        $ips = array_values(array_unique(array_filter(
            (array) config('kyc_api.legacy.allowed_ips', []),
            fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false
        )));

        if ($name === '' || mb_strlen($name) > 100) {
            return $this->fail_('The name must be 1-100 characters.');
        }
        if ($hash === '' || $secret === '') {
            return $this->fail_('KYC_API_TOKEN_SHA256 and KYC_API_SIGNING_SECRET must both be set in .env (then php artisan config:cache).');
        }
        if (! preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return $this->fail_('KYC_API_TOKEN_SHA256 is not a SHA-256 hex digest.');
        }
        if (KycApiClient::where('token_sha256', $hash)->exists()) {
            return $this->fail_('An API user with this token already exists; nothing imported.');
        }
        if (KycApiClient::where('name', $name)->exists()) {
            return $this->fail_("An API user named \"{$name}\" already exists.");
        }

        $client = KycApiClient::create([
            'name'           => $name,
            'token_sha256'   => $hash,
            'signing_secret' => $secret,
            'allowed_ips'    => $ips,
            'is_active'      => true,
        ]);
        // audit_logs needs a logged-in user; a console run has none, so this goes to the app log.
        Log::info('kyc_api_client.imported', ['client_id' => $client->id, 'name' => $name, 'allowed_ips' => $ips]);

        $this->info("API user #{$client->id} \"{$name}\" created from .env.");
        if ($ips === []) {
            $this->warn('It has no allowed IP yet: add the KYC server IP on Admin -> KYC API users before calls can pass.');
        } else {
            $this->line('Allowed IPs: ' . implode(', ', $ips));
        }
        $this->line('The KYC_API_* lines in .env are no longer read and can be removed.');

        return self::SUCCESS;
    }

    private function fail_(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
