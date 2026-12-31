<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * ffmpeg is a SYSTEM program (installed on the server OS, not via composer)
     * used to compress uploaded videos. Leave as "ffmpeg" when it's on the
     * system PATH. On shared hosting where you can't install system packages,
     * drop a static build somewhere and set the absolute path instead, e.g.
     * FFMPEG_PATH=/home/youruser/bin/ffmpeg
     */
    'ffmpeg' => [
        'path' => env('FFMPEG_PATH', 'ffmpeg'),

        // Quality dial for uploaded videos. Lower CRF = better quality, bigger
        // file. 24 is near-identical to the source while still ~5x smaller than
        // a raw phone upload; 26-28 shrink further but can soften fine text.
        'crf' => env('FFMPEG_CRF', 24),

        // Max output height. 720p is already sharp on a phone; 1080p sources
        // are downscaled, smaller sources are left as-is (never upscaled).
        'height' => env('FFMPEG_HEIGHT', 720),
    ],

    /*
     * Turns login IP addresses into a city / ISP for the admin Login History
     * page. Nothing to install — it's a plain HTTP call, batched (one request
     * per page of results), cached for 30 days, and the answer is stored on the
     * login_logs row so each IP is only ever fetched once.
     *
     * ip-api.com's free tier is HTTP-only and allows 15 batch calls a minute,
     * which is far more than an admin browsing a list will ever use. Only the
     * IP address is sent — no user data. Set IP_LOCATION_ENABLED=false to turn
     * the lookups off entirely; the page then just shows the raw IP.
     */
    'ip_location' => [
        'enabled'  => env('IP_LOCATION_ENABLED', true),
        'endpoint' => env('IP_LOCATION_ENDPOINT', 'http://ip-api.com/batch'),
        'timeout'  => env('IP_LOCATION_TIMEOUT', 5),
    ],

    /*
     * Omniware (Federal Bank) payment gateway — two-step hosted checkout.
     * The API key and SALT sign every request and verify every response;
     * they live only in .env on the server. Never send them to a frontend.
     *
     * mode: TEST runs the gateway's test flow with the real merchant keys
     *   (no money moves); LIVE takes real payments.
     * callback_base_url: public origin of THIS API that the gateway posts the
     *   result to (e.g. https://api.starupworld.com).
     * admin_hosts: hosts the browser may be sent back to after paying.
     *   Comma-separated host suffixes ("starupworld.com" covers subdomains).
     */
    'omniware' => [
        'api_url'           => env('OMNIWARE_API_URL', 'https://pgbiz.omniware.in'),
        'api_key'           => env('OMNIWARE_API_KEY'),
        'salt'              => env('OMNIWARE_SALT'),
        'mode'              => env('OMNIWARE_MODE', 'TEST'),
        'callback_base_url' => env('OMNIWARE_CALLBACK_BASE_URL'),
        'admin_hosts'       => env('OMNIWARE_ADMIN_HOSTS', 'starupworld.com,starup.in,startup.co.in,localhost,127.0.0.1'),
        'timeout'           => (int) env('OMNIWARE_TIMEOUT', 20),
        // Smallest online part payment, in rupees. TEMPORARILY 1 while we
        // test on LIVE; set OMNIWARE_MIN_PART=100 (or change this default)
        // once testing is done.
        'min_part'          => (float) env('OMNIWARE_MIN_PART', 1),
        // Payment tabs shown on Omniware's page, in this order: cc (cards),
        // nb (net banking), upi, w (wallet), atm, dp. Default "cc,upi" while
        // net banking fails on our LIVE account (raised with Omniware,
        // 2026-12). To bring net banking back: OMNIWARE_PAYMENT_OPTIONS=cc,nb,upi
        // Empty = every option enabled on the account.
        'payment_options'   => env('OMNIWARE_PAYMENT_OPTIONS', 'cc,upi'),
    ],

    // Android app (installed from our website, not Play). The PWA blocks any
    // app build below min_version_code with an "Update required" page.
    // Raise APP_MIN_VERSION_CODE only AFTER the new APK is live at
    // download_url. 0 = no forced update.
    'android_app' => [
        'min_version_code'    => (int) env('APP_MIN_VERSION_CODE', 0),
        'latest_version_code' => (int) env('APP_LATEST_VERSION_CODE', 0),
        'latest_version_name' => env('APP_LATEST_VERSION_NAME', ''),
        // Defaults to the versioned file on the website,
        // https://starupworld.com/starupworld_<latest_version_name>.apk, so a
        // release only needs APP_LATEST_VERSION_NAME changed.
        'download_url'        => env('APP_DOWNLOAD_URL')
            ?: 'https://starupworld.com/starupworld_' . (env('APP_LATEST_VERSION_NAME') ?: '1.3') . '.apk',
    ],

];
