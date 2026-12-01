# Changelog

## 1.1.0

- New tool: `outside_view`. Asks Sentinel to request the app's public URL
  once from each of its regions and reports the verdict, a summary and each
  region's status, HTTP code and response time. It is the only tool that
  calls out. It sends the URL and nothing else, only when called, never for
  a local or private address, and needs no account.
  `OPS_MCP_OUTSIDE_VIEW=false` switches it off and `OPS_MCP_OUTSIDE_URL`
  names the public address when `APP_URL` is not it.

## 1.0.0 (2026-12-01)

- `security` names every pending security upgrade in `pending_upgrades.security_packages`
  (package, installed and candidate versions, up to 60), and the `attention`
  line names the first eight and counts the rest. It used to give the count
  and name only the watched packages, so a box with 14 library fixes waiting
  showed the number and nothing else.
- The server reports version 1.0.0. The nine tool names and their fields are
  stable from here: a breaking change to either means a 2.0.
- README: what an answer looks like, and setup for clients other than Claude Code.

## 0.4.1 (2026-11-19)

- `security` lists a package on hold as installed, names held packages in
  `held_packages` and says in `attention` that apt will not upgrade them.
- `attention` gains a line when a data store port (MySQL, PostgreSQL, Redis,
  memcached, MongoDB, Elasticsearch) listens beyond loopback.
- `package_index.age_hours` is to a tenth of an hour.

## 0.4.0 (2026-11-19)

- New tool: `security`. What the box runs and what it is behind on, read
  without root from apt's cached data. `OPS_MCP_SECURITY=false` switches it off.

## 0.3.1 (2026-10-27)

- `config_sanity` warns when long-running processes still run from a release
  older than `current`.

## 0.3.0 (2026-10-27)

- New tool: `processes`. This app's long-running processes with the release
  each runs from, their age and the ports they hold.

## 0.2.1 (2026-10-26)

- `tail_log` works in apps that use immutable dates.

## 0.2.0 (2026-10-26)

- `tail_log` takes `since` and warns when another log was written more recently.
- The rate limit refuses in the JSON-RPC shape with `Retry-After`.
- `vitals` tells this app's processes apart from other apps on the same box.

## 0.1.2 (2026-10-26)

- The scheduler tick is recorded when `schedule:run` starts, so an app with
  nothing due no longer reads as "no recent tick".

## 0.1.1 (2026-10-26)

- Requires Laravel 12.41 or 13.
- `tail_log` reads the app's default channel when none is named.
- `vitals` answers on macOS and BSD too.

## 0.1.0 (2026-10-14)

- First release: `config_sanity`, `vitals`, `tail_log`, `list_logs`,
  `failed_jobs`, `queue_status` and `scheduler`, over stdio or a token-locked
  HTTP endpoint.
