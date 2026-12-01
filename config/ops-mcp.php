<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web endpoint
    |--------------------------------------------------------------------------
    |
    | The HTTP server is off until you turn it on and set a token. The local
    | (stdio) server, started with `php artisan mcp:start ops`, needs neither:
    | whoever can run artisan on the box can already read everything it reads.
    |
    */

    'enabled' => (bool) env('OPS_MCP_ENABLED', false),

    'path' => env('OPS_MCP_PATH', '/mcp/ops'),

    /*
    | A long random string. Generate one with `php artisan ops-mcp:token`.
    | Requests carry it as `Authorization: Bearer <token>`.
    */
    'token' => env('OPS_MCP_TOKEN'),

    /*
    | Comma-separated IPs or CIDR ranges allowed to call the web endpoint.
    | Empty allows any address (the token still applies).
    */
    'allowed_ips' => env('OPS_MCP_ALLOWED_IPS'),

    /*
    | Calls per minute per client IP on the web endpoint.
    */
    'rate_limit' => (int) env('OPS_MCP_RATE_LIMIT', 60),

    /*
    | Every tool call is logged (tool name and arguments, never the output)
    | to this channel. Null uses the default channel.
    */
    'log_channel' => env('OPS_MCP_LOG_CHANNEL'),

    /*
    | The handle of the local stdio server: `php artisan mcp:start ops`.
    */
    'local_handle' => 'ops',

    /*
    |--------------------------------------------------------------------------
    | Logs
    |--------------------------------------------------------------------------
    |
    | tail_log reads the files behind your `single` and `daily` log channels
    | and any file in storage/logs by its bare name. Files outside that
    | directory must be allow-listed here by a name of your choosing.
    |
    */

    'logs' => [
        'extra' => [
            // 'nginx-error' => '/var/log/nginx/error.log',
            // 'php-fpm' => '/var/log/php8.3-fpm.log',
        ],
        'max_lines' => 200,
        'max_bytes' => 32768,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queues
    |--------------------------------------------------------------------------
    |
    | Which connection and queue names queue_status reports. Null uses the
    | default connection. Queues a running Horizon supervisor declares are
    | added automatically.
    |
    */

    'queues' => [
        'connection' => env('OPS_MCP_QUEUE_CONNECTION'),
        'names' => ['default'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduler
    |--------------------------------------------------------------------------
    |
    | Laravel records nothing about when a scheduled task last ran. With this
    | on, the package listens to the scheduler's events and keeps the last
    | run of every task (and the scheduler's last tick) in the cache.
    |
    */

    'scheduler' => [
        'record' => (bool) env('OPS_MCP_RECORD_SCHEDULER', true),
        'ttl_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    |
    | The security tool reports the versions the box runs, pending upgrades
    | and public listeners. That is reconnaissance if a token leaks, so this
    | one tool can be switched off without touching the others.
    |
    | No advisories are built in: a list shipped in a package is stale by
    | its next release. Pin your own here if you want `attention` to name
    | them. `fixed` maps a release branch (major.minor) to the first fixed
    | version on it; a version on a branch older than every listed one is
    | reported as affected, one on any other unlisted branch is not. The
    | comparison is against upstream numbers, so a distribution build that
    | backports the fix still reads as below it. `software` is one of
    | nginx, php, openssl, openssh, redis, mysql, node.
    |
    */

    'security' => [
        'enabled' => (bool) env('OPS_MCP_SECURITY', true),
        'advisories' => [
            // [
            //     'id' => 'CVE-2026-0000',
            //     'software' => 'nginx',
            //     'fixed' => ['1.30' => '1.30.7', '1.31' => '1.31.9'],
            //     'summary' => 'optional', 'published' => '2026-11-18', 'workaround' => 'optional', 'url' => 'optional',
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outside view
    |--------------------------------------------------------------------------
    |
    | outside_view is the one tool that calls out. When it is called, it asks
    | Sentinel (sentinel.rootstuff.io) to request this app's public URL once
    | from each of its regions and reports what they saw. It sends that URL
    | and nothing else, needs no account, and sends nothing for a local or
    | private address. Switch it off here and no request ever leaves the box.
    |
    | `url` is the address to check when APP_URL is not the public one.
    |
    */

    'outside' => [
        'enabled' => (bool) env('OPS_MCP_OUTSIDE_VIEW', true),
        'url' => env('OPS_MCP_OUTSIDE_URL'),
        'endpoint' => env('OPS_MCP_OUTSIDE_ENDPOINT', 'https://sentinel.rootstuff.io/api/outside-check'),
    ],

];
