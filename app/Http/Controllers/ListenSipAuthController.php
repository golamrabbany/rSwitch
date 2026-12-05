<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use Illuminate\Http\Response;

/**
 * nginx auth_request target for /listen-sip. Only understands 2xx/401/403,
 * so guests get a plain 401 (no login redirect).
 */
class ListenSipAuthController extends Controller
{
    public function __invoke(): Response
    {
        $user = auth()->user();

        if (!$user) {
            return response('', 401);
        }

        if (!$user->isSuperAdmin() || !SystemSetting::get('webrtc_listen_enabled', false)) {
            return response('', 403);
        }

        return response('', 204);
    }
}
