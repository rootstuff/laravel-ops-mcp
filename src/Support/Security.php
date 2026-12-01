<?php

namespace Rootstuff\OpsMcp\Support;

use Symfony\Component\Process\Process;

/**
 * What this box runs and what it is behind on: the OS and kernel, the
 * versions of the software that faces the network with their package
 * strings, where the nginx package comes from, the upgrades apt already
 * knows about, whether a reboot is owed, how old the package index is,
 * whether unattended upgrades are on, which nginx site files enable
 * HTTP/2, and what listens on a public address.
 *
 * These are facts, not verdicts. The package ships no advisory list, so
 * nothing here says "you are fine": the reader compares the versions with
 * the advisory in front of them. Everything is read without root, from
 * files the app user can read and from apt's cached data, and nothing is
 * changed. The apt parts are Debian and Ubuntu only; elsewhere they come
 * back null and `notes` says why.
 *
 * The index age matters as much as the pending list: a box whose
 * `apt update` stopped running reports nothing pending and is the furthest
 * behind.
 */
final class Security
{
    /** Hours after which the package index is too old to trust the pending list. */
    public const STALE_INDEX_HOURS = 48;

    /** Packages whose pending upgrade is worth naming, not only counting. */
    private const WATCHED_PACKAGES = '/^(nginx|php\d|openssl|libssl|openssh|redis|mysql|mariadb|linux-image|sudo|curl|libcurl|nodejs|supervisor)/';

    private const MAX_NOTABLE = 40;

    /** Security upgrades are named in full up to this many; the count is always exact. */
    private const MAX_SECURITY_NAMED = 60;

    /** How many of them the one-line attention entry names before saying "and N more". */
    private const ATTENTION_NAMES = 8;

    /** Ports of data stores that are rarely meant to be reachable from outside the box. */
    private const DATA_PORTS = [3306 => 'MySQL', 5432 => 'PostgreSQL', 6379 => 'Redis', 9200 => 'Elasticsearch', 11211 => 'memcached', 27017 => 'MongoDB'];

    /**
     * @param  string|null  $fsRoot  Prefix for every file read (tests point this at a fake tree).
     * @param  (callable(list<string>, int): array{ok: bool, output: string, error: string})|null  $runner  Runs a command (tests replace it).
     * @return array<string, mixed>
     */
    public static function collect(?string $fsRoot = null, ?callable $runner = null, ?string $procRoot = null, ?string $appRoot = null): array
    {
        $fs = rtrim($fsRoot ?? '', '/');
        $proc = rtrim($procRoot ?? $fs.'/proc', '/');
        $run = $runner ?? self::run(...);
        $notes = [];

        $versions = [
            'nginx' => self::firstMatch($run(['nginx', '-v'], 5), '/nginx\/(\S+)/'),
            'php' => PHP_VERSION,
            'openssl' => self::firstMatch($run(['openssl', 'version'], 5), '/OpenSSL (\S+)/'),
            // "OpenSSH_9.6p1 Ubuntu-3ubuntu13.5, OpenSSL ..." on Ubuntu, "OpenSSH_9.9p1, LibreSSL ..." elsewhere.
            'openssh' => self::firstMatch($run(['ssh', '-V'], 5), '/OpenSSH_([^\s,]+)/'),
            'redis' => self::firstMatch($run(['redis-server', '--version'], 5), '/v=(\S+)/'),
            'mysql' => self::firstMatch($run(['mysql', '--version'], 5), '/(\d+\.\d+\.\d+)/'),
            'node' => self::firstMatch($run(['node', '--version'], 5), '/v(\S+)/'),
        ];

        $policy = self::aptPolicy($run, 'nginx');
        $upgrades = self::pendingUpgrades($run);
        $index = self::aptIndexAge($fs);
        $rebootRequired = file_exists($fs.'/var/run/reboot-required');
        $http2 = self::nginxHttp2Sites($fs);
        $listeners = self::publicListeners($proc, $appRoot);
        $installed = self::installedPackages($run);

        $advisories = [];

        foreach ($versions as $software => $version) {
            array_push($advisories, ...SecurityAdvisories::affecting($software, $version));
        }

        $attention = [];

        foreach ($advisories as $advisory) {
            $attention[] = "{$advisory['software']} {$advisory['installed']} is below the upstream fix for {$advisory['id']}".($advisory['fixed_in'] ? " ({$advisory['fixed_in']})" : '').'; a distribution build may carry the fix under an older number, see packages';
        }

        if ($rebootRequired) {
            $attention[] = 'A reboot is required to finish installed updates';
        }

        if (($upgrades['security'] ?? 0) > 0) {
            $attention[] = self::securityLine($upgrades['security'], array_column($upgrades['security_packages'], 'package'));
        }

        if ($index !== null && $index['age_hours'] > self::STALE_INDEX_HOURS) {
            $attention[] = "The package index is {$index['age_hours']} hours old, so pending upgrades are understated";
        }

        foreach ($installed['held'] ?? [] as $package) {
            $attention[] = "{$package} is on hold, so apt will not upgrade it";
        }

        foreach (self::exposedDataPorts($listeners ?? []) as $line) {
            $attention[] = $line;
        }

        if ($upgrades === null) {
            $notes[] = 'apt did not answer, so the package fields (nginx.package, packages, pending_upgrades) are null or empty. The apt parts are Debian and Ubuntu only; an empty attention list here says nothing about pending updates.';
        }

        if ($index === null) {
            $notes[] = 'no apt update stamp was found, so the age of the package index is unknown.';
        }

        if ($http2 !== null) {
            $notes[] = 'HTTP/2 is detected from the nginx site files the app user can read (`nginx -T` needs root): an `http2` set in nginx.conf or in an unreadable file is not seen.';
        }

        $notes[] = $listeners === null
            ? 'public listeners are read from /proc/net/tcp, which '.PHP_OS_FAMILY.' does not have.'
            : 'public listeners are host-wide, every app on the box included; `app_process` names the kind when one of this app\'s own processes holds the port. A firewall in front of the box is not visible from here.';

        $notes[] = 'php is the version answering this call (PHP-FPM over HTTP, the CLI over stdio); another PHP installed beside it is not listed.';

        if (SecurityAdvisories::configured() === 0) {
            $notes[] = 'no advisories are pinned in ops-mcp.security.advisories, so nothing was checked against a CVE: compare the versions and package strings with the advisory yourself.';
        }

        return [
            'hostname' => gethostname(),
            'attention' => $attention,
            'os' => self::osRelease($fs),
            'kernel' => trim($run(['uname', '-r'], 5)['output']) ?: null,
            'versions' => $versions,
            'packages' => $installed['packages'] ?? null,
            'held_packages' => $installed['held'] ?? null,
            'nginx' => [
                'package' => $policy,
                'http2' => $http2,
            ],
            'pending_upgrades' => $upgrades,
            'reboot_required' => [
                'required' => $rebootRequired,
                'packages' => self::rebootPackages($fs),
            ],
            'package_index' => $index,
            'unattended_upgrades' => self::unattendedUpgrades($fs),
            'public_listeners' => $listeners,
            'advisories' => [
                'pinned' => SecurityAdvisories::configured(),
                'affecting' => $advisories,
            ],
            'notes' => $notes,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * nginx -v and ssh -V answer on stderr, so both streams are searched.
     *
     * @param  array{ok: bool, output: string, error: string}  $ran
     */
    public static function firstMatch(array $ran, string $pattern): ?string
    {
        return preg_match($pattern, $ran['output']."\n".$ran['error'], $m) === 1 ? $m[1] : null;
    }

    /**
     * @return array{name: ?string, codename: ?string}
     */
    private static function osRelease(string $fs): array
    {
        $fields = [];

        foreach (self::lines($fs.'/etc/os-release') as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m) === 1) {
                $fields[$m[1]] = trim($m[2], "\"'");
            }
        }

        return ['name' => $fields['PRETTY_NAME'] ?? null, 'codename' => $fields['VERSION_CODENAME'] ?? null];
    }

    /**
     * Installed and candidate package versions, and the archive the
     * candidate comes from: the difference between "patched upstream" and
     * "patched for this box".
     *
     * @return array{installed: ?string, candidate: ?string, source: ?string}|null
     */
    private static function aptPolicy(callable $run, string $package): ?array
    {
        $ran = $run(['apt-cache', 'policy', $package], 10);

        if (! $ran['ok'] || trim($ran['output']) === '') {
            return null;
        }

        $out = $ran['output'];
        $candidate = preg_match('/Candidate:\s*(\S+)/', $out, $m) === 1 && $m[1] !== '(none)' ? $m[1] : null;
        $source = null;

        if ($candidate !== null) {
            // The version table: a version line, then one line per archive
            // that offers it. Take the first archive under the candidate,
            // skipping the local dpkg status entry.
            $under = false;

            foreach (preg_split('/\R/', $out) ?: [] as $line) {
                if (preg_match('/^\s+(?:\*\*\*\s+)?(\S+)\s+-?\d+\s*$/', $line, $m) === 1) {
                    $under = $m[1] === $candidate;

                    continue;
                }

                if ($under && preg_match('/^\s+-?\d+\s+(\S+)(?:\s+(\S+))?/', $line, $m) === 1 && ! str_starts_with($m[1], '/')) {
                    $source = trim($m[1].' '.($m[2] ?? ''));

                    break;
                }
            }
        }

        return [
            'installed' => preg_match('/Installed:\s*(\S+)/', $out, $m) === 1 && $m[1] !== '(none)' ? $m[1] : null,
            'candidate' => $candidate,
            'source' => $source,
        ];
    }

    /**
     * The package string of each installed package behind `versions`, so a
     * distribution build that backports a fix under an older upstream
     * number (Ubuntu's nginx 1.24.0-2ubuntuN) can be told from a build
     * that lacks it. A package on hold is installed too (dpkg prints it as
     * `hi`, not `ii`) and is listed under `held`: apt will not upgrade it,
     * security fixes included.
     *
     * @return array{packages: array<string, string>, held: list<string>}|null
     */
    private static function installedPackages(callable $run): ?array
    {
        $php = 'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $names = ['nginx', 'nginx-core', 'nginx-full', 'nginx-light', 'nginx-extras', $php.'-fpm', $php.'-cli', 'openssl', 'libssl3', 'libssl3t64', 'openssh-server', 'redis-server', 'mysql-server', 'mariadb-server', 'nodejs'];

        // dpkg-query exits 1 when any name is unknown and still prints the rest.
        $ran = $run(['dpkg-query', '-W', '-f', '${db:Status-Abbrev}\t${Package}\t${Version}\n', ...$names], 10);
        $packages = [];
        $held = [];

        foreach (preg_split('/\R/', $ran['output'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $cols = explode("\t", $line);

            // Status-Abbrev is the wanted state then the actual one: "ii" installed, "hi" installed and on hold.
            if (count($cols) === 3 && ($cols[0][1] ?? '') === 'i' && trim($cols[2]) !== '') {
                $packages[$cols[1]] = trim($cols[2]);

                if ($cols[0][0] === 'h') {
                    $held[] = $cols[1];
                }
            }
        }

        if ($packages === [] && ! $ran['ok'] && ! str_contains($ran['error'], 'no packages found')) {
            return null; // dpkg-query itself is missing
        }

        ksort($packages);
        sort($held);

        return ['packages' => $packages, 'held' => $held];
    }

    /**
     * Upgrades apt already knows about, from its cached index (no network,
     * no root). stderr carries apt's "does not have a stable CLI" warning
     * and is ignored.
     *
     * `security_packages` names every upgrade that comes from a -security
     * pocket, so the reader can judge them without opening a shell.
     * `notable` is the watched packages (web server, PHP, TLS, data stores,
     * kernel) whether or not the upgrade is a security one.
     *
     * @return array{total: int, security: int, security_packages: list<array{package: string, installed: ?string, candidate: ?string}>, notable: list<array{package: string, installed: ?string, candidate: ?string, security: bool}>}|null
     */
    private static function pendingUpgrades(callable $run): ?array
    {
        $ran = $run(['apt', 'list', '--upgradable'], 30);

        if (! $ran['ok']) {
            return null;
        }

        $total = 0;
        $security = 0;
        $securityPackages = [];
        $notable = [];

        foreach (preg_split('/\R/', $ran['output'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            // nginx/noble-updates,noble-security 1.24.0-2ubuntu7.5 amd64 [upgradable from: 1.24.0-2ubuntu7.1]
            if (preg_match('/^(\S+?)\/(\S+)\s+(\S+)\s+\S+\s+\[upgradable from: ([^\]]+)\]/', trim($line), $m) !== 1) {
                continue;
            }

            $isSecurity = str_contains($m[2], '-security');
            $total++;
            $security += $isSecurity ? 1 : 0;

            if ($isSecurity && count($securityPackages) < self::MAX_SECURITY_NAMED) {
                $securityPackages[] = ['package' => $m[1], 'installed' => $m[4], 'candidate' => $m[3]];
            }

            if (preg_match(self::WATCHED_PACKAGES, $m[1]) === 1 && count($notable) < self::MAX_NOTABLE) {
                $notable[] = ['package' => $m[1], 'installed' => $m[4], 'candidate' => $m[3], 'security' => $isSecurity];
            }
        }

        return ['total' => $total, 'security' => $security, 'security_packages' => $securityPackages, 'notable' => $notable];
    }

    /**
     * "3 security upgrades are pending: libexpat1, rsync, zip", naming the
     * first few and counting the rest.
     *
     * @param  list<string>  $packages
     */
    private static function securityLine(int $count, array $packages): string
    {
        $noun = $count === 1 ? 'security upgrade is' : 'security upgrades are';
        $named = array_slice($packages, 0, self::ATTENTION_NAMES);

        if ($named === []) {
            return "{$count} {$noun} pending";
        }

        $more = $count - count($named);

        return "{$count} {$noun} pending: ".implode(', ', $named).($more > 0 ? " and {$more} more" : '');
    }

    /**
     * When apt last refreshed its index, from the first stamp that exists.
     *
     * @return array{updated_at: string, age_hours: float, read_from: string}|null
     */
    private static function aptIndexAge(string $fs): ?array
    {
        foreach (['/var/lib/apt/periodic/update-success-stamp', '/var/lib/apt/lists/partial', '/var/cache/apt/pkgcache.bin'] as $path) {
            $mtime = file_exists($fs.$path) ? @filemtime($fs.$path) : false;

            if ($mtime) {
                return [
                    'updated_at' => date(DATE_ATOM, $mtime),
                    'age_hours' => round(max(0, time() - $mtime) / 3600, 1),
                    'read_from' => $path,
                ];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function rebootPackages(string $fs): array
    {
        return array_values(array_unique(array_filter(array_map('trim', self::lines($fs.'/var/run/reboot-required.pkgs')))));
    }

    /**
     * The two periodic switches, read from every file in apt.conf.d in
     * apt's own order, so a later file overrides an earlier one.
     *
     * @return array{update_package_lists: bool, unattended_upgrade: bool}|null
     */
    private static function unattendedUpgrades(string $fs): ?array
    {
        $files = glob($fs.'/etc/apt/apt.conf.d/*') ?: [];

        if ($files === []) {
            return null;
        }

        sort($files);
        $values = ['Update-Package-Lists' => null, 'Unattended-Upgrade' => null];

        foreach ($files as $file) {
            $conf = is_file($file) && is_readable($file) ? (string) @file_get_contents($file) : '';

            foreach (array_keys($values) as $key) {
                if (preg_match_all('/^\s*APT::Periodic::'.preg_quote($key, '/').'\s+"([^"]*)"/m', $conf, $m) > 0) {
                    $values[$key] = end($m[1]);
                }
            }
        }

        return [
            'update_package_lists' => (int) $values['Update-Package-Lists'] > 0,
            'unattended_upgrade' => (int) $values['Unattended-Upgrade'] > 0,
        ];
    }

    /**
     * Site config files that turn HTTP/2 on. Only what the app user can
     * read: `nginx -T` needs root.
     *
     * @return array{site_files: list<string>, scanned: int, unreadable: int}|null
     */
    private static function nginxHttp2Sites(string $fs): ?array
    {
        $files = array_merge(glob($fs.'/etc/nginx/sites-enabled/*') ?: [], glob($fs.'/etc/nginx/conf.d/*.conf') ?: []);

        if ($files === []) {
            return null;
        }

        $with = [];
        $unreadable = 0;

        foreach ($files as $file) {
            $conf = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;

            if ($conf === false) {
                $unreadable++;

                continue;
            }

            if (preg_match('/^\s*(listen\s[^;#]*\bhttp2\b|http2\s+on\s*;)/m', $conf) === 1) {
                $with[] = basename(dirname($file)).'/'.basename($file);
            }
        }

        sort($with);

        return ['site_files' => $with, 'scanned' => count($files), 'unreadable' => $unreadable];
    }

    /**
     * TCP sockets listening on an address other than loopback, from
     * /proc/net/tcp and tcp6. Host-wide by nature; a port one of this
     * app's own processes holds (the processes tool's scoping) is named.
     *
     * @return list<array{address: string, port: int, app_process: ?string}>|null
     */
    private static function publicListeners(string $proc, ?string $appRoot): ?array
    {
        if (! is_readable($proc.'/net/tcp')) {
            return null;
        }

        $mine = [];

        foreach (Processes::collect($proc, $appRoot)['processes'] as $process) {
            foreach ($process['listening'] as $port) {
                $mine[$port] ??= (string) $process['kind'];
            }
        }

        $listeners = [];

        foreach (['tcp', 'tcp6'] as $table) {
            $lines = self::lines("{$proc}/net/{$table}");
            array_shift($lines); // header

            foreach ($lines as $line) {
                $cols = preg_split('/\s+/', trim($line)) ?: [];

                if (count($cols) < 4 || $cols[3] !== '0A') {
                    continue;
                }

                $split = (int) strrpos($cols[1], ':');
                $address = self::decodeAddress(substr($cols[1], 0, $split));
                $port = (int) hexdec(substr($cols[1], $split + 1));

                if ($address === null || preg_match('/^(127\.|::1$|::ffff:127\.)/', $address) === 1) {
                    continue;
                }

                $listeners["{$address}|{$port}"] = ['address' => $address, 'port' => $port, 'app_process' => $mine[$port] ?? null];
            }
        }

        $listeners = array_values($listeners);
        usort($listeners, fn (array $a, array $b) => [$a['port'], $a['address']] <=> [$b['port'], $b['address']]);

        return $listeners;
    }

    /**
     * One line per data store listening beyond loopback. Whether a firewall
     * stands in front is not visible from inside the box, so the line says
     * what to check, not that the port is reachable.
     *
     * @param  list<array{address: string, port: int, app_process: ?string}>  $listeners
     * @return list<string>
     */
    private static function exposedDataPorts(array $listeners): array
    {
        $byPort = [];

        foreach ($listeners as $listener) {
            if (isset(self::DATA_PORTS[$listener['port']])) {
                $byPort[$listener['port']][] = $listener['address'];
            }
        }

        $lines = [];

        foreach ($byPort as $port => $addresses) {
            $lines[] = self::DATA_PORTS[$port]."'s port {$port} listens on ".implode(' and ', $addresses).', not only loopback: check that a firewall keeps it private';
        }

        return $lines;
    }

    /**
     * A /proc/net/tcp local address in text form. The kernel prints each
     * 32-bit word of the address in host byte order, so every 8 hex
     * characters are byte-reversed (little-endian hosts, which is every
     * box this is likely to meet).
     */
    public static function decodeAddress(string $hex): ?string
    {
        if (preg_match('/^(?:[0-9A-Fa-f]{8}|[0-9A-Fa-f]{32})$/', $hex) !== 1) {
            return null;
        }

        $bytes = '';

        foreach (str_split($hex, 8) as $word) {
            $bytes .= strrev((string) hex2bin($word));
        }

        $address = @inet_ntop($bytes);

        return $address === false ? null : $address;
    }

    /**
     * @return list<string>
     */
    private static function lines(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }

        return preg_split('/\R/', (string) @file_get_contents($path), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param  list<string>  $argv
     * @return array{ok: bool, output: string, error: string}
     */
    private static function run(array $argv, int $timeout): array
    {
        try {
            // PHP-FPM usually clears the environment, and nginx lives in
            // /usr/sbin, so the search path is spelled out. LC_ALL=C keeps
            // apt's "[upgradable from: ...]" in the language it is parsed in.
            $process = new Process($argv, null, [
                'PATH' => trim((string) getenv('PATH').':/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', ':'),
                'LC_ALL' => 'C',
            ]);
            $process->setTimeout($timeout);
            $process->run();

            return [
                'ok' => $process->isSuccessful(),
                'output' => $process->getOutput(),
                'error' => $process->getErrorOutput(),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'output' => '', 'error' => $e->getMessage()];
        }
    }
}
