<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Security & operations
    |--------------------------------------------------------------------------
    |
    | require_two_factor: every member must set up two-factor authentication
    | before using the app. error_report_email: where errors on the server are
    | reported (at most once per error and hour).
    |
    */

    'require_two_factor' => (bool) env('SECURITY_REQUIRE_TWO_FACTOR', false),

    // Finances, health, documents and the smart home stay closed for every member until they set up
    // the protected areas (approved devices and Face ID, App\Support\Security\Vault).
    'require_vault' => (bool) env('SECURITY_REQUIRE_VAULT', true),

    // Who may use addresses behind the VPN and in the server's own network (paperless, network drives,
    // smart home, mail server, webhooks): "admins" = households with an administrator, "all" = everyone.
    'private_network' => env('SECURITY_PRIVATE_NETWORK', 'admins'),

    'error_report_email' => env('ERROR_REPORT_EMAIL'),

    // Signed-in browsers without activity for this many minutes are signed out (0 = never).
    'idle_minutes' => (int) env('SECURITY_IDLE_MINUTES', 30),

    // Security log entries are kept this many days.
    'log_days' => (int) env('SECURITY_LOG_DAYS', 365),

    // App tokens (mobile app) unused for this many days stop working and are deleted (0 = never).
    'api_token_idle_days' => (int) env('SECURITY_API_TOKEN_IDLE_DAYS', 90),

    // Virus scan of uploads with the ClamAV daemon: its socket ("/var/run/clamav/clamd.ctl" or
    // "tcp://127.0.0.1:3310"); fail_closed rejects uploads while the scanner is unreachable.
    'clamav' => [
        'enabled' => (bool) env('CLAMAV_ENABLED', false),
        'socket' => env('CLAMAV_SOCKET', '/var/run/clamav/clamd.ctl'),
        'fail_closed' => (bool) env('CLAMAV_FAIL_CLOSED', false),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
    ],

];
