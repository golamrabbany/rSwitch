# KYC portal: switch BillingClient to username/password + JWT

For the KYC portal repo (`RG-KYC`, file `app/Services/Billing/BillingClient.php` as of `dc50588`).
rSwitch no longer reads `X-KYC-Timestamp` / `X-KYC-Signature`; it wants a JWT from
`POST /api/kyc/auth/token`. Endpoints, bodies, `Idempotency-Key` and error JSON are unchanged.

## 1. `.env` and `config/services.php`

```dotenv
BILLING_API_URL=https://rswitch.pacevoice.net/api
BILLING_API_USERNAME=kyc_portal
BILLING_API_PASSWORD=            # from rSwitch: Admin Management -> KYC API Users
BILLING_API_TIMEOUT=10
# remove BILLING_API_TOKEN and BILLING_API_SIGNING_SECRET
```

```php
// config/services.php, 'billing' => [...]
'url'      => env('BILLING_API_URL'),
'username' => env('BILLING_API_USERNAME'),
'password' => env('BILLING_API_PASSWORD'),
'timeout'  => env('BILLING_API_TIMEOUT', 10),
```

Then `php artisan config:cache`. The KYC server's cache store must be shared by all PHP workers
(redis/database/file — not `array`) so the token is reused, not fetched on every call.

## 2. `BillingClient`

Replace the token/secret fields, `isConfigured()`, `signature()`, `signRequests()` and the first part
of `send()`:

```php
use Illuminate\Support\Facades\Cache;

    private ?string $url;
    private ?string $username;
    private ?string $password;
    private int $timeout;

    private const TOKEN_CACHE_KEY = 'billing:kyc-api-token';

    public function __construct()
    {
        $this->url      = rtrim((string) config('services.billing.url'), '/') ?: null;
        $this->username = config('services.billing.username') ?: null;
        $this->password = config('services.billing.password') ?: null;
        $this->timeout  = (int) config('services.billing.timeout', 10);
    }

    public function isConfigured(): bool
    {
        return $this->url !== null && $this->username !== null && $this->password !== null;
    }

    /** A JWT from rSwitch, cached until 60 s before it expires. */
    private function accessToken(bool $fresh = false): string
    {
        if (! $fresh && is_string($cached = Cache::get(self::TOKEN_CACHE_KEY))) {
            return $cached;
        }

        try {
            $response = Http::baseUrl($this->url)->acceptJson()->asJson()->timeout($this->timeout)
                ->post('/kyc/auth/token', ['username' => $this->username, 'password' => $this->password]);
        } catch (ConnectionException $e) {
            throw new BillingException('Could not reach the billing API. Please try again.', 0, $e);
        }

        if ($response->failed() || ! is_string($token = $response->json('access_token'))) {
            logger()->warning('Billing API login failed', ['status' => $response->status()]);
            throw new BillingException($response->status() === 401
                ? 'Billing API login failed: check BILLING_API_USERNAME / BILLING_API_PASSWORD.'
                : ($response->json('message') ?: "Billing API login error (HTTP {$response->status()})."));
        }

        Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, (int) $response->json('expires_in', 900) - 60));

        return $token;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call, bool $retry = false, ?string $unreachableMessage = null): Response
    {
        if (!$this->isConfigured()) {
            throw BillingException::notConfigured();
        }

        $attempt = function (string $token) use ($call, $retry, $unreachableMessage): Response {
            $http = Http::baseUrl($this->url)
                ->withToken($token)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout);

            if ($retry) {
                // reads only: retry once on network failure, never on an HTTP error answer
                $http->retry(2, 300, fn ($e) => $e instanceof ConnectionException, throw: false);
            }

            try {
                return $call($http);
            } catch (ConnectionException $e) {
                throw new BillingException($unreachableMessage ?? 'Could not reach the billing API. Please try again.', 0, $e);
            } catch (RequestException $e) {
                return $e->response;
            }
        };

        $response = $attempt($this->accessToken());
        if ($response->status() === 401) {
            // Token expired or revoked (new password / user disabled): log in again once. A 401 means
            // rSwitch rejected the request before doing anything, so repeating it is safe.
            $response = $attempt($this->accessToken(fresh: true));
        }

        if ($response->failed()) {
            $message = $response->json('message') ?: "Billing API error (HTTP {$response->status()}).";
            logger()->warning('Billing API request failed', [
                'status' => $response->status(),
                'body'   => mb_substr($response->body(), 0, 500),
            ]);
            throw new BillingException($message);
        }

        return $response;
    }
```

Delete: `SIGNATURE_HEADER`, `TIMESTAMP_HEADER`, `signature()`, `signRequests()`, and the
`GuzzleHttp\Middleware` / `Psr\Http\Message\RequestInterface` imports. Update the class doc comment:
"Every request carries `Authorization: Bearer <JWT>` from `POST /kyc/auth/token`".

## 3. Tests (`tests/Feature/BillingClientTest.php`)

`Http::fake()` the login: `'*/kyc/auth/token' => Http::response(['access_token' => 'jwt-1', 'token_type' => 'Bearer', 'expires_in' => 900])`.
Replace the signature assertions with: every API request has `Authorization: Bearer jwt-1` and no
`X-KYC-Signature`; a 401 from an endpoint triggers exactly one new login and one repeat; a 401 from the
login itself throws a `BillingException` mentioning the username/password; the token is fetched once
for several calls (cache).

## 4. Order of switching

1. rSwitch admin sets a password for API user `kyc_portal` (Admin Management → KYC API Users → Edit or
   New password) and checks its Allowed IPs hold the KYC server's public IP.
2. Deploy this change on the KYC server with the new `.env`, `php artisan config:cache`.
3. Test: open a registration's number picker (calls `numbers/next`), or `php artisan tinker` →
   `app(App\Services\Billing\BillingClient::class)->isNumberFree('09603000001')`.
