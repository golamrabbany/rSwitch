<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Generate a fresh token + signing secret for the KYC portal integration.
 * Prints them once; nothing is written anywhere.
 */
class KycApiCredentials extends Command
{
    protected $signature = 'kyc-api:credentials';

    protected $description = 'Generate a new token and signing secret for the KYC provisioning API';

    public function handle(): int
    {
        $token  = Str::random(48);
        $secret = bin2hex(random_bytes(32));

        $this->line('# rSwitch .env (the token itself is NOT stored here, only its SHA-256)');
        $this->line('KYC_API_TOKEN_SHA256=' . hash('sha256', $token));
        $this->line('KYC_API_SIGNING_SECRET=' . $secret);
        $this->line('KYC_API_ALLOWED_IPS=<public IP of the KYC server>');
        $this->newLine();
        $this->line('# KYC portal .env');
        $this->line('BILLING_API_TOKEN=' . $token);
        $this->line('BILLING_API_SIGNING_SECRET=' . $secret);
        $this->newLine();
        $this->warn('Shown once. Then: php artisan config:cache on both servers.');

        return self::SUCCESS;
    }
}
