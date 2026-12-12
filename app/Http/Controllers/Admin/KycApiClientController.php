<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KycApiClient;
use App\Services\AuditService;
use App\Services\KycApi\KycApiClientIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super admin page for API users of /api/kyc. Plain token and secret are handed to the next page
 * through a one-request flash and are never stored, logged or audited in plain form.
 */
class KycApiClientController extends Controller
{
    private const SECRETS_FLASH = 'kyc_api_secrets';

    public function __construct(private KycApiClientIssuer $issuer) {}

    public function index(Request $request): View|Response
    {
        $clients = KycApiClient::withCount('accounts')->orderBy('name')->get();
        $secrets = $request->session()->get(self::SECRETS_FLASH);

        $response = response()->view('admin.kyc-api-clients.index', compact('clients', 'secrets'));
        if ($secrets !== null) {
            // A page holding a secret must not be kept by the browser or a proxy.
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    public function create(): View
    {
        return view('admin.kyc-api-clients.create');
    }

    public function store(Request $request): RedirectResponse
    {
        [$name, $ips] = $this->validated($request);

        [$client, $token, $secret] = $this->issuer->create($name, $ips, $request->user()->id);
        AuditService::logAction('kyc_api_client.created', $client, ['name' => $name, 'allowed_ips' => $ips]);

        return $this->withSecrets($client, $token, $secret, 'API user created. Copy the values below now: they will not be shown again.');
    }

    public function edit(KycApiClient $kycApiClient): View
    {
        return view('admin.kyc-api-clients.edit', ['client' => $kycApiClient]);
    }

    public function update(Request $request, KycApiClient $kycApiClient): RedirectResponse
    {
        [$name, $ips] = $this->validated($request, $kycApiClient);
        $old = ['name' => $kycApiClient->name, 'allowed_ips' => $kycApiClient->allowed_ips];

        $kycApiClient->update(['name' => $name, 'allowed_ips' => $ips]);
        AuditService::log('kyc_api_client.updated', $kycApiClient, $old, ['name' => $name, 'allowed_ips' => $ips]);

        return redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$name}\" updated.");
    }

    public function toggle(KycApiClient $kycApiClient): RedirectResponse
    {
        $kycApiClient->update(['is_active' => ! $kycApiClient->is_active]);
        $state = $kycApiClient->is_active ? 'enabled' : 'disabled';
        AuditService::logAction("kyc_api_client.{$state}", $kycApiClient, ['name' => $kycApiClient->name]);

        return redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$kycApiClient->name}\" {$state}.");
    }

    public function rotateToken(KycApiClient $kycApiClient): RedirectResponse
    {
        $token = $this->issuer->rotateToken($kycApiClient);
        AuditService::logAction('kyc_api_client.token_rotated', $kycApiClient, ['name' => $kycApiClient->name]);

        return $this->withSecrets($kycApiClient, $token, null, 'New token issued; the old one no longer works. Update BILLING_API_TOKEN on the KYC server now.');
    }

    public function rotateSecret(KycApiClient $kycApiClient): RedirectResponse
    {
        $secret = $this->issuer->rotateSecret($kycApiClient);
        AuditService::logAction('kyc_api_client.secret_rotated', $kycApiClient, ['name' => $kycApiClient->name]);

        return $this->withSecrets($kycApiClient, null, $secret, 'New signing secret issued; the old one no longer works. Update BILLING_API_SIGNING_SECRET on the KYC server now.');
    }

    public function destroy(KycApiClient $kycApiClient): RedirectResponse
    {
        if ($kycApiClient->accounts()->exists()) {
            return redirect()->route('admin.kyc-api-clients.index')
                ->with('error', "\"{$kycApiClient->name}\" has created accounts, so it is kept for the record. Disable it instead.");
        }

        AuditService::logAction('kyc_api_client.deleted', $kycApiClient, ['name' => $kycApiClient->name, 'allowed_ips' => $kycApiClient->allowed_ips]);
        $kycApiClient->delete();

        return redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$kycApiClient->name}\" deleted.");
    }

    /** @return array{0: string, 1: list<string>} */
    private function validated(Request $request, ?KycApiClient $ignore = null): array
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100', Rule::unique('kyc_api_clients', 'name')->ignore($ignore?->id)],
            'allowed_ips' => ['required', 'string', 'max:2000'],
        ]);

        $ips = array_values(array_unique(array_filter(
            preg_split('/[\s,]+/', $data['allowed_ips']) ?: [],
            fn ($ip) => $ip !== ''
        )));
        $bad = array_values(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) === false));

        if ($ips === []) {
            throw ValidationException::withMessages(['allowed_ips' => 'Enter at least one IP address.']);
        }
        if ($bad !== []) {
            throw ValidationException::withMessages(['allowed_ips' => 'Not a valid IP address: ' . implode(', ', $bad) . '. Use exact IPv4 or IPv6 addresses, no ranges.']);
        }

        return [trim($data['name']), $ips];
    }

    private function withSecrets(KycApiClient $client, ?string $token, ?string $secret, string $message): RedirectResponse
    {
        return redirect()->route('admin.kyc-api-clients.index')
            ->with('success', $message)
            ->with(self::SECRETS_FLASH, [
                'name'  => $client->name,
                'block' => KycApiClientIssuer::envBlock($token, $secret),
            ]);
    }
}
