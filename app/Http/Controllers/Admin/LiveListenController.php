<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Services\AuditService;
use App\Services\ListenTokenService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class LiveListenController extends Controller
{
    public function token(Request $request)
    {
        // Defense-in-depth: route middleware already restricts to super_admin.
        abort_unless(auth()->user()->isSuperAdmin(), 403);

        // One switch for all listening (user decision 6 Dec 2026): off = no listen at all,
        // classic included; on = WebRTC with classic as the in-modal fallback.
        if (! (bool) SystemSetting::get('webrtc_listen_enabled', false)) {
            return response()->json(['error' => 'disabled'], 409);
        }

        $data = $request->validate([
            'linked_id' => ['required', 'string', 'max:128'],
            'unique_id' => ['nullable', 'string', 'max:128'],
            'caller' => ['nullable', 'string', 'max:128'],
            'callee' => ['nullable', 'string', 'max:128'],
        ]);

        AuditService::logAction('call.listen.start', null, [
            'linked_id' => $data['linked_id'],
            'unique_id' => $data['unique_id'] ?? null,
            'caller' => $data['caller'] ?? null,
            'callee' => $data['callee'] ?? null,
        ]);

        $token = ListenTokenService::fromConfig()->mint(
            linkedId: $data['linked_id'],
            uid: (int) auth()->id(),
            ttlSeconds: 30,
        );

        return response()->json(['token' => $token]);
    }

    /**
     * Mint one-time WebRTC listen credentials via the engine.
     * The password is returned to the browser only; it is never logged or audited.
     */
    public function webrtc(Request $request)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);

        $data = $request->validate([
            'linked_id' => ['required', 'string', 'max:128'],
            'caller' => ['nullable', 'string', 'max:128'],
            'callee' => ['nullable', 'string', 'max:128'],
        ]);

        if (!SystemSetting::get('webrtc_listen_enabled', false)) {
            return response()->json(['error' => 'disabled'], 409);
        }

        $token = ListenTokenService::fromConfig()->mint(
            linkedId: $data['linked_id'],
            uid: (int) auth()->id(),
            ttlSeconds: 30,
        );

        try {
            $resp = Http::timeout(3)->acceptJson()->post(
                rtrim(config('services.python_api.url', 'http://127.0.0.1:8001'), '/') . '/api/webrtc-listen/credential',
                ['token' => $token],
            );
        } catch (ConnectionException $e) {
            return response()->json(['error' => 'engine_unavailable'], 502);
        }

        if ($resp->status() === 404) {
            return response()->json(['error' => 'call_ended'], 410);
        }
        $cred = $resp->json();
        if (!$resp->successful() || !isset($cred['user'], $cred['password'], $cred['domain'])) {
            return response()->json(['error' => 'engine_unavailable'], 502);
        }

        AuditService::logAction('call.listen.request', null, [
            'mode' => 'webrtc',
            'linked_id' => $data['linked_id'],
            'wl_user' => $cred['user'],
            'caller' => $data['caller'] ?? null,
            'callee' => $data['callee'] ?? null,
        ]);

        return response()->json([
            // url() honours URL::forceScheme('https') (Cloudflare Flexible SSL), unlike isSecure().
            'ws_url' => preg_replace('#^http#', 'ws', url('/listen-sip')),
            'user' => $cred['user'],
            'password' => $cred['password'],
            'domain' => $cred['domain'],
        ]);
    }
}
