<?php

namespace App\Services\KycApi;

use App\Models\KycApiIdempotency;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;

/**
 * Makes POST /api/kyc/accounts safe to retry.
 *
 * The row is inserted BEFORE any work: the primary key on `key` is the lock, so two
 * simultaneous approvals of one registration cannot both create a client. The first
 * response is stored encrypted and replayed for 24 h.
 */
class IdempotencyGuard
{
    public function begin(string $key, string $requestHash): IdempotencyResult
    {
        if ($this->claim($key, $requestHash)) {
            return IdempotencyResult::proceed();
        }

        $row = KycApiIdempotency::find($key);
        if ($row === null) {
            // Deleted between our insert attempt and this read (abandon or prune): try once more.
            return $this->claim($key, $requestHash)
                ? IdempotencyResult::proceed()
                : IdempotencyResult::conflict('Already in progress, try again shortly.');
        }

        $expired = $row->created_at->lt(now()->subHours((int) config('kyc_api.idempotency_ttl_hours', 24)));
        $stale = $row->completed_at === null
            && $row->created_at->lt(now()->subMinutes((int) config('kyc_api.in_progress_stale_minutes', 10)));

        if ($expired || $stale) {
            $row->delete();

            return $this->claim($key, $requestHash)
                ? IdempotencyResult::proceed()
                : IdempotencyResult::conflict('Already in progress, try again shortly.');
        }

        if (! hash_equals($row->request_hash, $requestHash)) {
            return IdempotencyResult::conflict('Idempotency-Key reused with a different request.');
        }

        if ($row->completed_at === null) {
            return IdempotencyResult::conflict('Already in progress, try again shortly.');
        }

        return IdempotencyResult::replay(
            (int) $row->status_code,
            json_decode(Crypt::decryptString($row->response), true)
        );
    }

    public function complete(string $key, int $status, array $body): void
    {
        KycApiIdempotency::whereKey($key)->update([
            'status_code'  => $status,
            'response'     => Crypt::encryptString(json_encode($body)),
            'completed_at' => now(),
        ]);
    }

    /** The request failed: forget the key so the admin can retry. */
    public function abandon(string $key): void
    {
        KycApiIdempotency::whereKey($key)->whereNull('completed_at')->delete();
    }

    private function claim(string $key, string $requestHash): bool
    {
        try {
            KycApiIdempotency::create(['key' => $key, 'request_hash' => $requestHash, 'created_at' => now()]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
