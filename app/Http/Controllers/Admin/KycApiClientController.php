<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KycApiClient;
use App\Services\AuditService;
use App\Models\SystemSetting;
use App\Services\KycApi\KycApiCredentials;
use App\Services\KycApi\KycApiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super admin page for API users of /api/kyc (username + password, whitelisted IPs). A password is
 * shown once, through a one-request flash, and is stored only hashed; it is never logged or audited.
 * Changing the password or disabling a user revokes its JWTs at once.
 */
class KycApiClientController extends Controller
{
    private const SECRETS_FLASH = 'kyc_api_secrets';

    public function index(Request $request): View|Response
    {
        $clients = KycApiClient::withCount('accounts')->orderBy('name')->get();
        $secrets = $request->session()->get(self::SECRETS_FLASH);
        $setup = $this->setupSteps($clients);
        $form = $this->formState($request, $clients);

        $response = response()->view('admin.kyc-api-clients.index', compact('clients', 'secrets', 'setup', 'form'));
        if ($secrets !== null) {
            // A page holding a password must not be kept by the browser or a proxy.
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /**
     * What still stops the API from accepting calls, for the checklist at the top of the list.
     *
     * @return array{ready: bool, steps: list<array{label: string, done: bool, hint: string, url: string}>}
     */
    private function setupSteps($clients): array
    {
        $settings = app(KycApiSettings::class);
        $active = $clients->where('is_active', true);
        $withPassword = $active->filter(fn (KycApiClient $c) => ! empty($c->getAttributes()['password']));
        $withIp = $active->filter(fn (KycApiClient $c) => $c->allowed_ips !== []);
        $settingsUrl = route('admin.settings.index');

        $steps = [
            ['label' => 'An active API user', 'done' => $active->isNotEmpty(), 'hint' => 'Create one with "New API user".', 'url' => route('admin.kyc-api-clients.index', ['modal' => 'create'])],
            ['label' => 'Its password is set', 'done' => $withPassword->isNotEmpty(), 'hint' => 'Use the key button on its row.', 'url' => ''],
            ['label' => "The KYC server's IP is allowed", 'done' => $withIp->isNotEmpty(), 'hint' => 'Edit the API user and add the public IP.', 'url' => ''],
            ['label' => 'Rate group chosen', 'done' => $settings->parent() !== null && $settings->rateGroupId() !== null, 'hint' => 'System Settings → KYC API.', 'url' => $settingsUrl],
            ['label' => 'API switched on', 'done' => (bool) SystemSetting::get('kyc_api_enabled', false), 'hint' => 'System Settings → KYC API → Enable.', 'url' => $settingsUrl],
        ];

        return ['ready' => $settings->isReady() && $withPassword->intersect($withIp)->isNotEmpty(), 'steps' => $steps];
    }

    /** Which add/edit modal opens on the list, with the input and errors of a failed save. */
    private function formState(Request $request, $clients): array
    {
        $errors = $request->session()->get('errors')?->getBag('default');
        $failed = $errors !== null && $errors->any() && is_string(old('_form'));

        $open = match (true) {
            $failed => old('_form'),
            $request->query('modal') === 'create' => 'create',
            $clients->contains('id', (int) $request->query('edit')) => 'edit:' . (int) $request->query('edit'),
            default => null,
        };

        return [
            'open'   => $open,
            'old'    => $failed ? [
                'name'        => (string) old('name', ''),
                'username'    => (string) old('username', ''),
                'allowed_ips' => (string) old('allowed_ips', ''),
                'generate'    => (bool) old('generate_password'),
            ] : null,
            'errors' => $failed ? array_map(fn ($m) => $m[0], $errors->getMessages()) : (object) [],
        ];
    }

    /** The old page addresses now open the modal on the list. */
    public function create(): RedirectResponse
    {
        return redirect()->route('admin.kyc-api-clients.index', ['modal' => 'create']);
    }

    /** API reference for the KYC portal's developer (the same page as docs, served inside rSwitch). */
    public function docs(): Response
    {
        return response(file_get_contents(resource_path('docs/kyc-api-reference.html')), 200, [
            'Content-Type'  => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $password = $this->newPassword($request, required: true);

        $client = DB::transaction(function () use ($data, $password, $request) {
            $client = KycApiClient::create($data + ['password' => Hash::make($password), 'is_active' => true, 'created_by' => $request->user()->id]);
            AuditService::logAction('kyc_api_client.created', $client, $this->auditValues($client));

            return $client;
        });

        return $this->withSecrets($client, $password, 'API user created. Copy the values below now: the password will not be shown again.');
    }

    public function edit(KycApiClient $kycApiClient): RedirectResponse
    {
        return redirect()->route('admin.kyc-api-clients.index', ['edit' => $kycApiClient->id]);
    }

    public function update(Request $request, KycApiClient $kycApiClient): RedirectResponse
    {
        $data = $this->validated($request, $kycApiClient);
        $password = $this->newPassword($request, required: false);
        $old = $this->auditValues($kycApiClient);

        DB::transaction(function () use ($kycApiClient, $data, $password, $old) {
            $kycApiClient->update($data);
            AuditService::log('kyc_api_client.updated', $kycApiClient, $old, $this->auditValues($kycApiClient));
            if ($password !== null) {
                $this->changePassword($kycApiClient, $password);
            }
        });

        return $password !== null
            ? $this->withSecrets($kycApiClient, $password, "API user \"{$kycApiClient->name}\" updated with a new password; its current tokens no longer work.")
            : redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$kycApiClient->name}\" updated.");
    }

    public function password(Request $request, KycApiClient $kycApiClient): RedirectResponse
    {
        $password = $this->newPassword($request, required: true);
        DB::transaction(fn () => $this->changePassword($kycApiClient, $password));

        return $this->withSecrets($kycApiClient, $password, 'New password set; the old one and every token issued with it stop working now. Update BILLING_API_PASSWORD on the KYC server.');
    }

    public function toggle(KycApiClient $kycApiClient): RedirectResponse
    {
        $kycApiClient->update(['is_active' => ! $kycApiClient->is_active]);
        if (! $kycApiClient->is_active) {
            $kycApiClient->revokeTokens();
        }
        $state = $kycApiClient->is_active ? 'enabled' : 'disabled';
        AuditService::logAction("kyc_api_client.{$state}", $kycApiClient, ['name' => $kycApiClient->name, 'username' => $kycApiClient->username]);

        return redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$kycApiClient->name}\" {$state}.");
    }

    public function destroy(KycApiClient $kycApiClient): RedirectResponse
    {
        if ($kycApiClient->accounts()->exists()) {
            return redirect()->route('admin.kyc-api-clients.index')
                ->with('error', "\"{$kycApiClient->name}\" has created accounts, so it is kept for the record. Disable it instead.");
        }

        AuditService::logAction('kyc_api_client.deleted', $kycApiClient, $this->auditValues($kycApiClient));
        $kycApiClient->delete();

        return redirect()->route('admin.kyc-api-clients.index')->with('success', "API user \"{$kycApiClient->name}\" deleted.");
    }

    private function changePassword(KycApiClient $client, string $password): void
    {
        // Hash here, not via the model's "hashed" cast: the cast stores a value that already looks
        // like a hash as-is, so a typed password such as "$2y$12$..." would never log in.
        $client->update(['password' => Hash::make($password)]);
        $client->revokeTokens();
        AuditService::logAction('kyc_api_client.password_changed', $client, ['name' => $client->name, 'username' => $client->username]);
    }

    /** A typed password (min length) or a generated one; null when optional and neither was given. */
    private function newPassword(Request $request, bool $required): ?string
    {
        if ($request->boolean('generate_password')) {
            return KycApiCredentials::generatePassword();
        }

        $typed = (string) $request->input('password', '');
        if ($typed === '' && ! $required) {
            return null;
        }
        if (mb_strlen($typed) < KycApiCredentials::MIN_PASSWORD) {
            throw ValidationException::withMessages([
                'password' => 'Enter a password of at least ' . KycApiCredentials::MIN_PASSWORD . ' characters, or tick "Generate a password".',
            ]);
        }
        // bcrypt ignores everything after 72 bytes, so a longer password would be partly unchecked.
        if (strlen($typed) > KycApiCredentials::MAX_PASSWORD_BYTES) {
            throw ValidationException::withMessages([
                'password' => 'Use at most ' . KycApiCredentials::MAX_PASSWORD_BYTES . ' bytes (letters and digits count 1 each; Bangla and other non-Latin letters count 3).',
            ]);
        }

        return $typed;
    }

    /** @return array{name: string, username: string, allowed_ips: list<string>} */
    private function validated(Request $request, ?KycApiClient $ignore = null): array
    {
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100', 'regex:/^[^\p{Cc}]+$/u', Rule::unique('kyc_api_clients', 'name')->ignore($ignore?->id)],
            'username'    => ['required', 'string', 'regex:/^[a-z0-9._-]{3,50}$/', Rule::unique('kyc_api_clients', 'username')->ignore($ignore?->id)],
            'allowed_ips' => ['required', 'string', 'max:2000'],
        ], [
            'username.regex' => 'Use 3-50 lower-case letters, digits, dots, dashes or underscores.',
        ]);

        $ips = array_values(array_unique(array_filter(
            preg_split('/[\s,]+/', $data['allowed_ips']) ?: [],
            fn ($ip) => $ip !== ''
        )));
        $bad = array_values(array_filter($ips, fn ($ip) => KycApiClient::normalizeIp($ip) === null));

        if ($ips === []) {
            throw ValidationException::withMessages(['allowed_ips' => 'Enter at least one IP address.']);
        }
        if ($bad !== []) {
            throw ValidationException::withMessages(['allowed_ips' => 'Not a valid IP address: ' . implode(', ', $bad) . '. Use exact IPv4 or IPv6 addresses, no ranges.']);
        }

        return ['name' => trim($data['name']), 'username' => $data['username'], 'allowed_ips' => $ips];
    }

    private function auditValues(KycApiClient $client): array
    {
        return ['name' => $client->name, 'username' => $client->username, 'allowed_ips' => $client->allowed_ips];
    }

    private function withSecrets(KycApiClient $client, ?string $password, string $message): RedirectResponse
    {
        return redirect()->route('admin.kyc-api-clients.index')
            ->with('success', $message)
            ->with(self::SECRETS_FLASH, [
                'name'  => $client->name,
                'block' => KycApiCredentials::envBlock($client->username, $password),
            ]);
    }
}
