<?php

/**
 * Laravel side of docker/sipp/run-webrtc-listen.sh (run inside laravel.test).
 *
 *   php docker/webrtc-test/admin.php session            logged-in super admin session: prints COOKIE_NAME/COOKIE_VALUE/SESSION_ID
 *   php docker/webrtc-test/admin.php logout <session>   deletes that session row
 *   php docker/webrtc-test/admin.php setting [0|1]      prints webrtc_listen_enabled; with a value, sets it
 *   php docker/webrtc-test/admin.php token <linked_id>  a signed listen token for the engine's credential endpoint
 *
 * The browser test needs a super admin session without the OTP login: this writes
 * one through Laravel's own session store and encrypts the cookie exactly as the
 * EncryptCookies middleware would.
 */

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\ListenTokenService;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$action = $argv[1] ?? '';

if ($action === 'session') {
    $admin = User::where('role', 'super_admin')->where('status', 'active')->orderBy('id')->firstOrFail();
    $session = app('session')->driver();
    $session->start();
    $session->put(Auth::guard('web')->getName(), $admin->id);
    $session->save();

    $name = config('session.cookie');
    $key = app('encrypter')->getKey();
    $value = app('encrypter')->encrypt(CookieValuePrefix::create($name, $key).$session->getId(), false);
    echo "ADMIN_ID={$admin->id}\nCOOKIE_NAME={$name}\nCOOKIE_VALUE={$value}\nSESSION_ID={$session->getId()}\n";
    exit(0);
}

if ($action === 'logout') {
    DB::table(config('session.table', 'sessions'))->where('id', $argv[2] ?? '')->delete();
    exit(0);
}

if ($action === 'setting') {
    if (isset($argv[2])) {
        SystemSetting::set('webrtc_listen_enabled', $argv[2] === '1' ? '1' : '0');
    }
    echo SystemSetting::get('webrtc_listen_enabled', false) ? "1\n" : "0\n";
    exit(0);
}

if ($action === 'token') {
    $admin = User::where('role', 'super_admin')->orderBy('id')->firstOrFail();
    echo ListenTokenService::fromConfig()->mint(linkedId: $argv[2] ?? '', uid: $admin->id, ttlSeconds: 30), "\n";
    exit(0);
}

fwrite(STDERR, "usage: session | logout <id> | setting [0|1] | token <linked_id>\n");
exit(2);
