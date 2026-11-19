<?php

use Illuminate\Support\Facades\File;
use Rootstuff\OpsMcp\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * A fake /proc and a fake site: two releases, `current` pointing at the new
 * one, an old SSR pair still alive (its node child holding the port), a new
 * SSR wrapper, a Horizon master, and a stranger from another app.
 *
 * @return array{proc: string, root: string}
 */
function fakeProc(string $base): array
{
    $root = $base.'/site';
    $proc = $base.'/proc';
    File::ensureDirectoryExists($root.'/releases/old');
    File::ensureDirectoryExists($root.'/releases/new');
    File::ensureDirectoryExists($base.'/elsewhere');
    symlink('releases/new', $root.'/current');

    File::ensureDirectoryExists($proc.'/net');
    file_put_contents($proc.'/uptime', "100000.00 50000.00\n");
    // sl local rem st ... inode: one LISTEN (0A) on 0x3592 = 13714 held by inode 777, one ESTABLISHED on another inode
    file_put_contents($proc.'/net/tcp', "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n   0: 0100007F:3592 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001        0 777 1 0000000000000000 100 0 0 10 0\n   1: 0100007F:0050 0100007F:A1B2 01 00000000:00000000 00:00000000 00000000  1001        0 888 1 0000000000000000 100 0 0 10 0\n");
    file_put_contents($proc.'/net/tcp6', "  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n");

    $add = function (int $pid, string $cwd, array $argv, int $ageSeconds, int $ppid = 1, array $sockets = []) use ($proc) {
        File::ensureDirectoryExists("{$proc}/{$pid}/fd");
        symlink($cwd, "{$proc}/{$pid}/cwd");
        file_put_contents("{$proc}/{$pid}/cmdline", implode("\0", $argv)."\0");
        $startTicks = (100000 - $ageSeconds) * 100;
        file_put_contents("{$proc}/{$pid}/stat", "{$pid} (php artisan) S {$ppid} {$pid} {$pid} 0 -1 4194560 100 0 0 0 5 1 0 0 20 0 1 0 {$startTicks} 100000 1000 18446744073709551615 0 0 0 0 0 0 0 0 0 0 0 0 17 0 0 0 0 0 0\n");
        foreach ($sockets as $fd => $inode) {
            symlink("socket:[{$inode}]", "{$proc}/{$pid}/fd/{$fd}");
        }
    };

    $add(1001, $root.'/releases/old', ['php8.3', 'artisan', 'inertia:start-ssr'], 43200);
    $add(1002, $root.'/releases/old', ['node', $root.'/releases/old/bootstrap/ssr/ssr.js'], 43190, 1001, [5 => 777, 6 => 888]);
    $add(1003, $root.'/releases/new', ['php8.3', 'artisan', 'inertia:start-ssr'], 600);
    $add(1004, $base.'/elsewhere', ['php8.3', 'artisan', 'horizon'], 99999);
    $add(1005, $root.'/releases/new', ['php8.3', '/home/forge/site/current/artisan', 'horizon'], 1000);
    $add(1006, $root.'/releases/new', ['php8.3', 'artisan', 'horizon:work', 'redis', '--name=default', '--token=abcdefgh12345678'], 990, 1005);

    return ['proc' => $proc, 'root' => $root];
}

/**
 * A fake Ubuntu box for the security tool: an /etc and /var tree under
 * `$base/box`, and a command runner that answers from canned output the
 * way the real commands do (nginx and ssh on stderr, apt's CLI warning on
 * stderr). Commands not in the list fail, as on a box without them.
 *
 * @param  array<string, array{0: bool, 1: string, 2?: string}>  $commands  Overrides, keyed by the command line.
 * @return array{fs: string, runner: Closure}
 */
function fakeBox(string $base, array $commands = []): array
{
    $fs = $base.'/box';

    foreach (['/etc/apt/apt.conf.d', '/etc/nginx/sites-enabled', '/etc/nginx/conf.d', '/var/run', '/var/lib/apt/periodic'] as $dir) {
        File::ensureDirectoryExists($fs.$dir);
    }

    file_put_contents($fs.'/etc/os-release', "PRETTY_NAME=\"Ubuntu 24.04.3 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nVERSION=\"24.04.3 LTS (Noble Numbat)\"\nVERSION_CODENAME=noble\nID=ubuntu\n");
    file_put_contents($fs.'/etc/apt/apt.conf.d/10periodic', "APT::Periodic::Update-Package-Lists \"0\";\nAPT::Periodic::Unattended-Upgrade \"0\";\n");
    file_put_contents($fs.'/etc/apt/apt.conf.d/20auto-upgrades', "APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"1\";\n");
    file_put_contents($fs.'/etc/nginx/sites-enabled/example.com', "server {\n    listen 443 ssl http2;\n    server_name example.com;\n}\n");
    file_put_contents($fs.'/etc/nginx/sites-enabled/modern.example', "server {\n    listen 443 ssl;\n    http2 on;\n}\n");
    file_put_contents($fs.'/etc/nginx/sites-enabled/plain.example', "server {\n    listen 80;\n    # listen 443 ssl http2;\n}\n");
    touch($fs.'/var/lib/apt/periodic/update-success-stamp', time() - 3 * 3600);

    $php = 'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

    $answers = $commands + [
        'nginx -v' => [true, '', "nginx version: nginx/1.24.0 (Ubuntu)\n"],
        'openssl version' => [true, "OpenSSL 3.0.13 30 Jan 2024 (Library: OpenSSL 3.0.13 30 Jan 2024)\n"],
        'ssh -V' => [true, '', "OpenSSH_9.6p1 Ubuntu-3ubuntu13.5, OpenSSL 3.0.13 30 Jan 2024\n"],
        'redis-server --version' => [true, "Redis server v=7.0.15 sha=00000000:0 malloc=jemalloc-5.3.0 bits=64 build=d81b8ff71cfb150e\n"],
        'mysql --version' => [true, "mysql  Ver 8.0.40-0ubuntu0.24.04.1 for Linux on x86_64 ((Ubuntu))\n"],
        'node --version' => [true, "v22.11.0\n"],
        'uname -r' => [true, "6.8.0-48-generic\n"],
        'apt-cache policy nginx' => [true, "nginx:\n  Installed: 1.24.0-2ubuntu7.1\n  Candidate: 1.24.0-2ubuntu7.5\n  Version table:\n     1.24.0-2ubuntu7.5 500\n        500 http://archive.ubuntu.com/ubuntu noble-updates/main amd64 Packages\n        500 http://security.ubuntu.com/ubuntu noble-security/main amd64 Packages\n *** 1.24.0-2ubuntu7.1 100\n        100 /var/lib/dpkg/status\n     1.24.0-2ubuntu7 500\n        500 http://archive.ubuntu.com/ubuntu noble/main amd64 Packages\n"],
        'apt list --upgradable' => [true, "Listing...\nnginx/noble-updates,noble-security 1.24.0-2ubuntu7.5 amd64 [upgradable from: 1.24.0-2ubuntu7.1]\nlibssl3t64/noble-updates,noble-security 3.0.13-0ubuntu3.6 amd64 [upgradable from: 3.0.13-0ubuntu3.4]\nopenssh-server/noble-updates 1:9.6p1-3ubuntu13.13 amd64 [upgradable from: 1:9.6p1-3ubuntu13.5]\ntzdata/noble-updates,noble-security 2025b-0ubuntu0.24.04.1 all [upgradable from: 2024a-3ubuntu1.1]\nvim-security-notes/noble-updates 1.2 all [upgradable from: 1.1]\n", "\nWARNING: apt does not have a stable CLI interface. Use with caution in scripts.\n\n"],
        'dpkg-query' => [false, "ii \tnginx\t1.24.0-2ubuntu7.1\nii \t{$php}-fpm\t8.3.6-0ubuntu0.24.04.2\nii \topenssl\t3.0.13-0ubuntu3.4\nrc \tmariadb-server\t1:10.11.8-0ubuntu0.24.04.1\nun \tnodejs\t\n", "dpkg-query: no packages found matching nginx-core\n"],
    ];

    $runner = function (array $argv, int $timeout) use ($answers): array {
        $line = implode(' ', $argv);

        foreach ($answers as $command => $answer) {
            if ($line === $command || str_starts_with($line, $command.' ')) {
                return ['ok' => $answer[0], 'output' => $answer[1], 'error' => $answer[2] ?? ''];
            }
        }

        return ['ok' => false, 'output' => '', 'error' => "sh: 1: exec: {$argv[0]}: not found"];
    };

    return ['fs' => $fs, 'runner' => $runner];
}
