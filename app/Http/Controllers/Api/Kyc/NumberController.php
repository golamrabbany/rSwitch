<?php

namespace App\Http\Controllers\Api\Kyc;

use App\Http\Controllers\Controller;
use App\Services\KycApi\KycApiSettings;
use App\Services\KycApi\NumberAllocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Number availability for the KYC portal. Read-only. */
class NumberController extends Controller
{
    public function __construct(private NumberAllocator $numbers, private KycApiSettings $settings) {}

    /** GET /api/kyc/numbers/{number} — free, or why not (sip_account | did | outside_range). */
    public function show(string $number): JsonResponse
    {
        $reason = $this->numbers->status([$number], $this->settings->sipRanges())[$number];

        return response()->json(['number' => $number, 'free' => $reason === null, 'reason' => $reason]);
    }

    /** POST /api/kyc/numbers/check {"numbers": [...]} — up to 50 numbers, answered in the order sent. */
    public function check(Request $request): JsonResponse
    {
        $numbers = $request->validate([
            'numbers'   => ['required', 'array', 'min:1', 'max:50'],
            'numbers.*' => ['required', 'string', 'distinct', 'regex:/^[0-9]{6,20}$/'],
        ])['numbers'];

        $data = [];
        foreach ($this->numbers->status(array_values($numbers), $this->settings->sipRanges()) as $number => $reason) {
            $data[] = ['number' => (string) $number, 'free' => $reason === null, 'reason' => $reason];
        }

        return response()->json(['data' => $data]);
    }

    /** GET /api/kyc/numbers/available?from=&count= — the next free numbers (count 1-50, default 10). */
    public function available(Request $request): JsonResponse
    {
        $v = $request->validate([
            'from'  => ['required', 'string', 'regex:/^[0-9]{6,20}$/'],
            'count' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $ranges = $this->settings->sipRanges();

        if (! $this->numbers->inRanges($v['from'], $ranges)) {
            return response()->json(['message' => "Number {$v['from']} is outside the allowed range."], 422);
        }

        return response()->json(['data' => $this->numbers->freeNumbers($v['from'], $ranges, (int) ($v['count'] ?? 10))]);
    }

    /** GET /api/kyc/numbers/ranges — the SIP number ranges KYC numbers must be in; none = no limit. */
    public function ranges(): JsonResponse
    {
        $ranges = array_values(array_map(
            fn (array $r) => ['start' => (string) $r['start'], 'end' => (string) $r['end']],
            array_filter($this->settings->sipRanges() ?? [], fn ($r) => isset($r['start'], $r['end']))
        ));

        return response()->json(['limited' => $ranges !== [], 'ranges' => $ranges]);
    }

    /** GET /api/kyc/numbers/next?from= */
    public function next(Request $request): JsonResponse
    {
        $from = $request->validate(['from' => ['required', 'string', 'regex:/^[0-9]{6,20}$/']])['from'];

        $number = $this->numbers->nextFree($from, $this->settings->sipRanges());

        return $number === null
            ? response()->json(['message' => "No free number found after {$from}."], 404)
            : response()->json(['number' => $number]);
    }
}
