<?php

namespace App\Http\Controllers\V1\Api;

use App\Http\Controllers\Controller;

/**
 * GET app-version (public) — which Android app builds may still be used.
 *
 * The Android app is a WebView around the PWA and is installed from our
 * website, not Play, so it cannot update itself. The PWA calls this on start:
 * when it runs inside an app build older than min_version_code, it shows a
 * full-screen "Update required" page with download_url and nothing else.
 *
 * Set in .env (config/services.php 'android_app'); min_version_code 0 = no
 * forced update.
 */
class AppVersionController extends Controller
{
    public function show()
    {
        $cfg = config('services.android_app');

        return response()->json([
            'success' => true,
            'data'    => [
                'min_version_code'    => (int) ($cfg['min_version_code'] ?? 0),
                'latest_version_code' => (int) ($cfg['latest_version_code'] ?? 0),
                'latest_version_name' => (string) ($cfg['latest_version_name'] ?? ''),
                'download_url'        => (string) ($cfg['download_url'] ?? ''),
            ],
        ], 200)->header('Cache-Control', 'no-store');
    }
}
