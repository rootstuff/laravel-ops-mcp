# laravel-ops-mcp

Ask your agent why production is throwing 500s, and let it go read the logs.

This is a read-only MCP server that lives inside your Laravel app. Claude
Code, Cursor or any other MCP client can read your logs, queues, failed
jobs, scheduler and the state of the box. Nobody opens SSH. It runs wherever
your app runs, whether that's Forge, a VPS or your own hardware.

```bash
composer require rootstuff/laravel-ops-mcp
claude mcp add laravel-ops -- php artisan mcp:start ops
```

Then ask it something: "why did the nightly import not run?", "what's in the
log since the last deploy?", "is this box behind on security updates?"

## What an answer looks like

This is a real check of one of my servers, shortened, with the versions and
names taken out. The question was "check the server".

> The server is healthy and patched. One thing needs doing: security upgrades
> are waiting in apt.
>
> - PHP and nginx are current. The box was rebooted 14 hours ago and no
>   reboot is owed.
> - Debug is off, config and routes are cached, the database and cache
>   answer, storage is writable.
> - Every long-running process runs from the current release. None is stale.
> - No errors in the logs for two days and no failed jobs in 30.
>
> Needs attention: 14 security upgrades are pending, and two packages are on
> hold, so apt won't upgrade them without you.

That same check is why the tool now names each pending security package. It
used to give the count and leave you to open a shell to see what they were.

## What it exposes

Nine tools, every one read-only, nothing that takes a path or a command:

| Tool | Answers |
|---|---|
| `config_sanity` | The checklist behind most production surprises: debug on in production, a missing `APP_KEY`, config and route caches not built, `array` or `sync` drivers in production, whether the database, cache and Redis answer, whether `storage` and `bootstrap/cache` are writable, whether the scheduler is ticking, whether long-running processes (SSR, Horizon, queue workers) still run from a release older than `current`. Driver names and verdicts only, never values. |
| `vitals` | Laravel and PHP versions, environment, the release directory, maintenance mode, opcache, host uptime, load, memory, disk; host-wide php-fpm and nginx counts; and this app's own Horizon, `queue:work` and Inertia SSR processes with the Horizon master's age, told apart from other apps on the same box by their working directory under `/proc` (a `releases/<sha>` layout counts every release). Memory comes from `/proc/meminfo`, so it is null off Linux; whatever is null says why in `host.notes`. |
| `tail_log` | The last lines of a log: the app's default channel when you name none, or a channel by name (`single` and `daily`, plus `{channel}-yesterday`), any file in `storage/logs` by name, or a path you allow-list. A plain tail reads the last 256 KB of the file; a case-insensitive `grep` or a `since` (`30m`, `2h`, `1d`, or an ISO time) streams the last 16 MB and keeps the last matches. Warns when another named log was written more recently than the one you read, the stale `laravel.log` beside a live daily file. Redacted before it leaves. |
| `list_logs` | The channels and the files `tail_log` can read, with sizes and last write. |
| `processes` | This app's long-running processes, told apart from other apps on the box by working directory: pid, parent, age, the release each runs from and whether it is still current, listening TCP ports, and the command. Horizon master, supervisors and workers, `queue:work`, the Inertia SSR wrapper and its node child, `schedule:work`, Octane, Reverb. Answers "did it restart on deploy?" and "which old process still holds the port?". Linux (`/proc`); elsewhere a best-effort match on command lines. |
| `failed_jobs` | Failed jobs over a window grouped by queue, job class and the normalised exception line, most frequent first, plus the newest ten with ids for `queue:retry`. |
| `queue_status` | Pending, delayed and reserved jobs per queue with the age of the oldest. With Horizon: every master and supervisor, processes per queue, and the declared queues no process is on. |
| `scheduler` | Every scheduled task with its expression, next due time and last run, and whether `schedule:run` has ticked recently. |
| `security` | What the box runs and what it is behind on, for "are we exposed to today's CVE?": OS and kernel; nginx, PHP, OpenSSL, OpenSSH, Redis, MySQL and Node versions with their installed package strings and which are on hold; the nginx package's installed and candidate versions and the archive the candidate comes from; pending upgrades with every `-security` one named and the other notable packages listed; whether a reboot is owed and by which packages; when apt last refreshed its index; whether unattended upgrades are on; which nginx site files enable HTTP/2; the TCP sockets listening on a non-loopback address. `attention` at the top lists what needs doing, a held package and a data store (Redis, MySQL, memcached and the like) listening beyond loopback included. Facts, not verdicts (see Safety). |

Laravel keeps no record of past scheduled runs, so the package listens to the
scheduler's own events and keeps the last run of each task in your cache,
plus a tick every time `schedule:run` starts (whether or not anything was
due). That's the one thing it writes.

## Install

```bash
composer require rootstuff/laravel-ops-mcp
```

### Local, over stdio

Nothing to configure. Whoever can run artisan on a box can already read
everything the server reads.

```bash
claude mcp add laravel-ops -- php artisan mcp:start ops
```

### Remote, over HTTP

Generate a token, put it in `.env`, and turn the endpoint on:

```bash
php artisan ops-mcp:token
```

```dotenv
OPS_MCP_ENABLED=true
OPS_MCP_TOKEN=<the generated token>
```

If the app caches its routes (Forge deploys do), rebuild the cache after
turning the endpoint on, and reload PHP-FPM if OPcache has timestamp
validation off, as it does on Forge. Until both happen the route stays a
404 even though `route:list` shows it:

```bash
php artisan route:cache && sudo service php8.3-fpm reload
```

Then connect:

```bash
claude mcp add --transport http laravel-ops https://your-app.example/mcp/ops \
  --header "Authorization: Bearer <the generated token>"
```

### Other clients

Cursor and most other clients take the same two setups as JSON. Local:

```json
{
  "mcpServers": {
    "laravel-ops": { "command": "php", "args": ["artisan", "mcp:start", "ops"] }
  }
}
```

Remote:

```json
{
  "mcpServers": {
    "laravel-ops": {
      "url": "https://your-app.example/mcp/ops",
      "headers": { "Authorization": "Bearer <the generated token>" }
    }
  }
}
```

The file's name and place differ by client (Cursor reads `.cursor/mcp.json`),
so check your client's docs for where it goes. A client that can only sign
in with OAuth can't use the remote endpoint, which takes a bearer token.

## Safety

The web endpoint is off by default and refuses every request until a token
of at least 32 characters is configured. The token is compared in constant
time. An optional IP allow-list (`OPS_MCP_ALLOWED_IPS`, comma-separated
addresses or CIDR ranges) and a per-IP rate limit (`OPS_MCP_RATE_LIMIT`,
60 a minute by default) sit in front of it; every refusal, the rate limit
included, is a JSON-RPC error. Every tool call is logged with its
arguments, never its output (so don't grep for a secret).

Log names resolve to a channel, a bare file name inside `storage/logs`, or
a name you allow-listed in the config. A path, `..`, or anything else comes
back as "unknown log". Every line of log output and every error message
passes through a redactor that strips bearer tokens, labelled passwords and
secrets, cloud and payment keys, and credentials inside connection URLs.

Everything reads through the application. If the app is down, this server
is down with it. It answers for 500s, stuck queues, a cron that stopped and
a full disk, not for a dead host.

The `security` tool reads apt's cached data, so its package fields are
Debian and Ubuntu only and come back null anywhere else. It runs without
root and changes nothing, which also means it never runs `apt update`: it
reports the age of the package index instead, and an index more than 48
hours old goes in `attention`, because a box whose `apt update` stopped
running shows nothing pending and is the furthest behind. HTTP/2 detection
reads the site files the app user can read (`nginx -T` needs root), so an
`http2` set in `nginx.conf` or in an unreadable file isn't seen. Public
listeners come from `/proc/net/tcp` and cover the whole host, and a
firewall in front of the box isn't visible from inside it.

It reports facts and leaves the verdict to whoever is reading the advisory.
There's no built-in CVE list, because one shipped in a package is stale by
the next release and would tell you you're fine when you aren't. A
distribution build can carry a backported fix under an older upstream
number (Ubuntu's nginx `1.24.0-2ubuntuN`), which is why the package string
sits beside each version. If you want `attention` to name specific
advisories, pin your own in `ops-mcp.security.advisories`.

Versions and open ports are reconnaissance if a token leaks. Set
`OPS_MCP_SECURITY=false` to switch this one tool off and keep the rest.

## Configuration

```bash
php artisan vendor:publish --tag=ops-mcp-config
```

`config/ops-mcp.php` covers the endpoint path, the token, the allow-list,
the rate limit, the log channel for the call log, extra log files by name,
which queue connection and queue names to report, whether to record
scheduler runs, whether the `security` tool is on, and any advisories you
pin for it.

## Requirements

PHP 8.2 or newer, Laravel 12.41 or 13, and [laravel/mcp](https://github.com/laravel/mcp) 1.x.
Laravel 11 is out because laravel/mcp 1.x needs `illuminate/json-schema`, which
first shipped in Laravel 12.41.

## Who made this

[Rootstuff](https://rootstuff.io), which makes
[Sentinel](https://sentinel.rootstuff.io), the uptime monitoring service.
This package started as Sentinel's own operator tools and was pulled out so
any Laravel app can have them.

MIT licensed.
