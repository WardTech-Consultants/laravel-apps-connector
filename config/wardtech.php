<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Central Server URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the Wardtech dashboard that status reports are sent to.
    | Every request is made relative to this value.
    |
    */

    'url' => env('WARDTECH_URL', 'https://apps.wardtech.co.uk'),

    /*
    |--------------------------------------------------------------------------
    | API Token
    |--------------------------------------------------------------------------
    |
    | Bearer token used to authenticate this application against the central
    | server. Keep it in your .env file — never commit it. This is the only
    | secret the package touches.
    |
    */

    'token' => env('WARDTECH_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Master switch. When false, `wardtech:report` exits without sending
    | anything. Handy for local/dev environments.
    |
    */

    'enabled' => env('WARDTECH_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeout
    |--------------------------------------------------------------------------
    |
    | Maximum number of seconds to wait when talking to the central server.
    |
    */

    'timeout' => (int) env('WARDTECH_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    |
    | The package registers a daily report on the framework scheduler. Disable
    | it here if you would rather trigger `wardtech:report` yourself (e.g. from
    | a deploy hook or your own cron entry).
    |
    */

    'schedule' => [
        'enabled' => env('WARDTECH_SCHEDULE', true),
        'time' => env('WARDTECH_SCHEDULE_TIME', '03:00'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mail Failures
    |--------------------------------------------------------------------------
    |
    | Watches outgoing mail and reports messages that fail to send, plus a
    | mail-health heartbeat, to the dashboard. Only metadata is sent:
    | recipients, subject, the error and when it happened, never the body.
    |
    | Failures are posted at the end of the request or job they happened in,
    | with a short timeout. Anything that could not be delivered is retried by
    | `wardtech:mail-report`, which also sends the heartbeat, on the schedule
    | below (cron expression, hourly by default).
    |
    */

    'mail' => [
        'enabled' => env('WARDTECH_MAIL', true),
        'timeout' => (int) env('WARDTECH_MAIL_TIMEOUT', 5),
        'schedule' => env('WARDTECH_MAIL_SCHEDULE', '0 * * * *'),
    ],

];
