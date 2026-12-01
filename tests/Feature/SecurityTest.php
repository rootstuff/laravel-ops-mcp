<?php

use Rootstuff\OpsMcp\Mcp\OpsServer;
use Rootstuff\OpsMcp\Mcp\Tools\SecurityTool;
use Rootstuff\OpsMcp\Support\Security;
use Rootstuff\OpsMcp\Support\SecurityAdvisories;

it('reports a Debian-family box with security upgrades pending', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    ['proc' => $proc, 'root' => $root] = fakeProc($this->logDir);

    // Public sockets beside fakeProc's loopback one: 0.0.0.0:443 (someone else's nginx),
    // 0.0.0.0:13715 held by this app's new SSR wrapper, [::]:80, and a loopback [::1]:6379.
    file_put_contents($proc.'/net/tcp', "   2: 00000000:01BB 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 900 1 0000000000000000 100 0 0 10 0\n   3: 00000000:3593 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001        0 901 1 0000000000000000 100 0 0 10 0\n", FILE_APPEND);
    file_put_contents($proc.'/net/tcp6', "   0: 00000000000000000000000000000000:0050 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 902 1 0000000000000000 100 0 0 10 0\n   1: 00000000000000000000000001000000:18EB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 903 1 0000000000000000 100 0 0 10 0\n", FILE_APPEND);
    symlink('socket:[901]', $proc.'/1003/fd/7');

    $report = Security::collect($fs, $runner, $proc, $root);

    expect($report['attention'])->toBe(['3 security upgrades are pending: nginx, libssl3t64, tzdata'])
        ->and($report['os'])->toBe(['name' => 'Ubuntu 24.04.3 LTS', 'codename' => 'noble'])
        ->and($report['kernel'])->toBe('6.8.0-48-generic')
        ->and($report['versions'])->toBe(['nginx' => '1.24.0', 'php' => PHP_VERSION, 'openssl' => '3.0.13', 'openssh' => '9.6p1', 'redis' => '7.0.15', 'mysql' => '8.0.40', 'node' => '22.11.0'])
        ->and($report['nginx']['package'])->toBe(['installed' => '1.24.0-2ubuntu7.1', 'candidate' => '1.24.0-2ubuntu7.5', 'source' => 'http://archive.ubuntu.com/ubuntu noble-updates/main'])
        ->and($report['nginx']['http2'])->toBe(['site_files' => ['sites-enabled/example.com', 'sites-enabled/modern.example'], 'scanned' => 3, 'unreadable' => 0])
        ->and($report['pending_upgrades']['total'])->toBe(5)
        ->and($report['pending_upgrades']['security'])->toBe(3)
        ->and(array_column($report['pending_upgrades']['notable'], 'package'))->toBe(['nginx', 'libssl3t64', 'openssh-server'])
        ->and($report['pending_upgrades']['notable'][0])->toBe(['package' => 'nginx', 'installed' => '1.24.0-2ubuntu7.1', 'candidate' => '1.24.0-2ubuntu7.5', 'security' => true])
        ->and($report['pending_upgrades']['notable'][2]['security'])->toBeFalse()
        ->and($report['pending_upgrades']['security_packages'])->toBe([
            ['package' => 'nginx', 'installed' => '1.24.0-2ubuntu7.1', 'candidate' => '1.24.0-2ubuntu7.5'],
            ['package' => 'libssl3t64', 'installed' => '3.0.13-0ubuntu3.4', 'candidate' => '3.0.13-0ubuntu3.6'],
            ['package' => 'tzdata', 'installed' => $report['pending_upgrades']['security_packages'][2]['installed'], 'candidate' => $report['pending_upgrades']['security_packages'][2]['candidate']],
        ])
        ->and($report['reboot_required'])->toBe(['required' => false, 'packages' => []])
        ->and($report['package_index'])->toMatchArray(['age_hours' => 3.0, 'read_from' => '/var/lib/apt/periodic/update-success-stamp'])
        ->and($report['unattended_upgrades'])->toBe(['update_package_lists' => true, 'unattended_upgrade' => true])
        ->and($report['public_listeners'])->toBe([
            ['address' => '::', 'port' => 80, 'app_process' => null],
            ['address' => '0.0.0.0', 'port' => 443, 'app_process' => null],
            ['address' => '0.0.0.0', 'port' => 13715, 'app_process' => 'ssr'],
        ])
        ->and($report['advisories'])->toBe(['pinned' => 0, 'affecting' => []]);

    // Installed package strings sit beside the upstream numbers; removed (rc) and unknown (un) packages are left out.
    expect($report['packages'])->toHaveKey('nginx', '1.24.0-2ubuntu7.1')
        ->toHaveKey('openssl', '3.0.13-0ubuntu3.4')
        ->not->toHaveKey('mariadb-server')
        ->not->toHaveKey('nodejs');

    expect(implode(' ', $report['notes']))->toContain('nginx -T')->toContain('no advisories are pinned');
});

it('puts a stale package index in the attention list even with nothing pending', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir, ['apt list --upgradable' => [true, "Listing...\n", "\nWARNING: apt does not have a stable CLI interface. Use with caution in scripts.\n\n"]]);
    touch($fs.'/var/lib/apt/periodic/update-success-stamp', time() - 393 * 86400 - 60);

    $report = Security::collect($fs, $runner, $this->logDir.'/no-proc');

    expect($report['pending_upgrades'])->toBe(['total' => 0, 'security' => 0, 'security_packages' => [], 'notable' => []])
        ->and($report['package_index']['age_hours'])->toBe(9432.0)
        ->and($report['attention'])->toBe(['The package index is 9432 hours old, so pending upgrades are understated']);
});

it('falls back to another stamp when the periodic one is missing, and says which', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    unlink($fs.'/var/lib/apt/periodic/update-success-stamp');
    mkdir($fs.'/var/cache/apt', 0777, true);
    touch($fs.'/var/cache/apt/pkgcache.bin', time() - 50 * 3600);

    $index = Security::collect($fs, $runner, $this->logDir.'/no-proc')['package_index'];

    expect($index)->toMatchArray(['age_hours' => 50.0, 'read_from' => '/var/cache/apt/pkgcache.bin']);
});

it('reports an owed reboot and the packages asking for it', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    file_put_contents($fs.'/var/run/reboot-required', "*** System restart required ***\n");
    file_put_contents($fs.'/var/run/reboot-required.pkgs', "linux-image-6.8.0-87-generic\nlinux-base\nlinux-image-6.8.0-87-generic\n");

    $report = Security::collect($fs, $runner, $this->logDir.'/no-proc');

    expect($report['reboot_required'])->toBe(['required' => true, 'packages' => ['linux-image-6.8.0-87-generic', 'linux-base']])
        ->and($report['attention'][0])->toBe('A reboot is required to finish installed updates');
});

it('returns nulls, not an error, on a box without apt', function () {
    $empty = $this->logDir.'/not-debian';
    mkdir($empty);
    $missing = fn (array $argv, int $timeout) => ['ok' => false, 'output' => '', 'error' => "sh: {$argv[0]}: command not found"];

    $report = Security::collect($empty, $missing, $empty.'/proc');

    expect($report['attention'])->toBe([])
        ->and($report['os'])->toBe(['name' => null, 'codename' => null])
        ->and($report['kernel'])->toBeNull()
        ->and($report['versions'])->toBe(['nginx' => null, 'php' => PHP_VERSION, 'openssl' => null, 'openssh' => null, 'redis' => null, 'mysql' => null, 'node' => null])
        ->and($report['packages'])->toBeNull()
        ->and($report['held_packages'])->toBeNull()
        ->and($report['nginx'])->toBe(['package' => null, 'http2' => null])
        ->and($report['pending_upgrades'])->toBeNull()
        ->and($report['reboot_required'])->toBe(['required' => false, 'packages' => []])
        ->and($report['package_index'])->toBeNull()
        ->and($report['unattended_upgrades'])->toBeNull()
        ->and($report['public_listeners'])->toBeNull()
        ->and(implode(' ', $report['notes']))->toContain('apt did not answer')->toContain('says nothing about pending updates');
});

it('finds versions printed on stderr', function (string $stdout, string $stderr, string $pattern, ?string $expected) {
    expect(Security::firstMatch(['ok' => true, 'output' => $stdout, 'error' => $stderr], $pattern))->toBe($expected);
})->with([
    'nginx -v on stderr' => ['', "nginx version: nginx/1.29.3\n", '/nginx\/(\S+)/', '1.29.3'],
    'ssh -V on stderr, Ubuntu build' => ['', "OpenSSH_9.6p1 Ubuntu-3ubuntu13.5, OpenSSL 3.0.13 30 Jan 2024\n", '/OpenSSH_([^\s,]+)/', '9.6p1'],
    'ssh -V on stderr, upstream build' => ['', "OpenSSH_9.9p1, LibreSSL 3.3.6\n", '/OpenSSH_([^\s,]+)/', '9.9p1'],
    'stdout still works' => ["v22.11.0\n", '', '/v(\S+)/', '22.11.0'],
    'nothing printed' => ['', '', '/nginx\/(\S+)/', null],
]);

it('names no archive when the candidate is only the installed copy', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir, ['apt-cache policy nginx' => [true, "nginx:\n  Installed: 1.28.0-1+ubuntu24.04.1+deb.sury.org+1\n  Candidate: 1.28.0-1+ubuntu24.04.1+deb.sury.org+1\n  Version table:\n *** 1.28.0-1+ubuntu24.04.1+deb.sury.org+1 100\n        100 /var/lib/dpkg/status\n     1.24.0-2ubuntu7.5 500\n        500 http://archive.ubuntu.com/ubuntu noble-updates/main amd64 Packages\n"]]);

    expect(Security::collect($fs, $runner, $this->logDir.'/no-proc')['nginx']['package'])
        ->toBe(['installed' => '1.28.0-1+ubuntu24.04.1+deb.sury.org+1', 'candidate' => '1.28.0-1+ubuntu24.04.1+deb.sury.org+1', 'source' => null]);
});

it('lets a later apt.conf.d file switch unattended upgrades off', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    file_put_contents($fs.'/etc/apt/apt.conf.d/99local', "APT::Periodic::Unattended-Upgrade \"0\";\n");

    expect(Security::collect($fs, $runner, $this->logDir.'/no-proc')['unattended_upgrades'])
        ->toBe(['update_package_lists' => true, 'unattended_upgrade' => false]);
});

it('reports the index age to a tenth of an hour, so 47.6 is not read as 47', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    touch($fs.'/var/lib/apt/periodic/update-success-stamp', time() - (int) (12.7 * 3600));

    $report = Security::collect($fs, $runner, $this->logDir.'/no-proc');

    expect($report['package_index']['age_hours'])->toBe(12.7)
        ->and($report['attention'])->toBe(['3 security upgrades are pending: nginx, libssl3t64, tzdata']);

    touch($fs.'/var/lib/apt/periodic/update-success-stamp', time() - (int) (48.3 * 3600));

    expect(Security::collect($fs, $runner, $this->logDir.'/no-proc')['attention'])->toContain('The package index is 48.3 hours old, so pending upgrades are understated');
});

it('lists a held package as installed and says apt will not upgrade it', function () {
    $php = 'php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir, ['dpkg-query' => [false, "hi \tnginx\t1.28.0-1+ubuntu24.04.1+deb.sury.org+1\nii \t{$php}-fpm\t8.3.6-0ubuntu0.24.04.2\nun \tnodejs\t\n", "dpkg-query: no packages found matching nginx-core\n"]]);

    $report = Security::collect($fs, $runner, $this->logDir.'/no-proc');

    expect($report['packages'])->toHaveKey('nginx', '1.28.0-1+ubuntu24.04.1+deb.sury.org+1')
        ->and($report['held_packages'])->toBe(['nginx'])
        ->and($report['attention'])->toContain('nginx is on hold, so apt will not upgrade it');
});

it('puts a data store listening beyond loopback in the attention list', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    ['proc' => $proc, 'root' => $root] = fakeProc($this->logDir);

    // Redis on 0.0.0.0 and [::], memcached on a private address, MySQL on loopback only, nginx on 443.
    file_put_contents($proc.'/net/tcp', "   2: 00000000:18EB 00000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 900 1 0000000000000000 100 0 0 10 0\n   3: 0500000A:2BCB 00000000:0000 0A 00000000:00000000 00:00000000 00000000   113        0 901 1 0000000000000000 100 0 0 10 0\n   4: 0100007F:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000   114        0 902 1 0000000000000000 100 0 0 10 0\n   5: 00000000:01BB 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 903 1 0000000000000000 100 0 0 10 0\n", FILE_APPEND);
    file_put_contents($proc.'/net/tcp6', "   0: 00000000000000000000000000000000:18EB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000   112        0 904 1 0000000000000000 100 0 0 10 0\n", FILE_APPEND);

    $attention = Security::collect($fs, $runner, $proc, $root)['attention'];

    expect($attention)->toContain("Redis's port 6379 listens on 0.0.0.0 and ::, not only loopback: check that a firewall keeps it private")
        ->toContain("memcached's port 11211 listens on 10.0.0.5, not only loopback: check that a firewall keeps it private")
        ->and(implode(' ', $attention))->not->toContain('MySQL')->not->toContain('443');
});

it('decodes /proc/net/tcp addresses', function (string $hex, ?string $address) {
    expect(Security::decodeAddress($hex))->toBe($address);
})->with([
    ['0100007F', '127.0.0.1'],
    ['00000000', '0.0.0.0'],
    ['0A01A8C0', '192.168.1.10'],
    ['00000000000000000000000000000000', '::'],
    ['00000000000000000000000001000000', '::1'],
    ['0000000000000000FFFF00000100007F', '::ffff:127.0.0.1'],
    ['B80D0120000000000000000001000000', '2001:db8::1'],
    ['nonsense', null],
]);

it('ships no advisories, and checks the ones you pin by release branch', function (string $installed, bool $affected, ?string $fixedIn) {
    expect(SecurityAdvisories::verdict($installed, ['1.30' => '1.30.7', '1.31' => '1.31.9']))->toBe(['affected' => $affected, 'fixed_in' => $fixedIn]);
})->with([
    'below the fix on the stable branch' => ['1.30.6', true, '1.30.7'],
    'the fix on the stable branch' => ['1.30.7', false, '1.30.7'],
    'below the fix on the mainline branch' => ['1.31.8', true, '1.31.9'],
    'past the fix on the mainline branch' => ['1.31.10', false, '1.31.9'],
    'an older branch with no fix of its own' => ['1.24.0', true, '1.30.7'],
    'the branch just below the oldest fixed one' => ['1.29.3', true, '1.30.7'],
    'a newer branch' => ['1.32.0', false, null],
]);

it('puts a pinned advisory the box is below into the attention list', function () {
    expect(config('ops-mcp.security.advisories'))->toBe([]);

    config()->set('ops-mcp.security.advisories', [
        ['id' => 'CVE-TEST-1', 'software' => 'nginx', 'fixed' => ['1.30' => '1.30.7', '1.31' => '1.31.9'], 'summary' => 'HTTP/2 flaw'],
        ['id' => 'CVE-TEST-2', 'software' => 'redis', 'fixed' => ['7.0' => '7.0.15']],
    ]);

    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir);
    $report = Security::collect($fs, $runner, $this->logDir.'/no-proc');

    expect($report['advisories']['pinned'])->toBe(2)
        ->and($report['advisories']['affecting'])->toHaveCount(1)
        ->and($report['advisories']['affecting'][0])->toMatchArray(['id' => 'CVE-TEST-1', 'software' => 'nginx', 'installed' => '1.24.0', 'fixed_in' => '1.30.7'])
        ->and($report['attention'][0])->toContain('nginx 1.24.0 is below the upstream fix for CVE-TEST-1 (1.30.7)')
        ->and(implode(' ', $report['notes']))->not->toContain('no advisories are pinned');

    expect(SecurityAdvisories::affecting('nginx', '1.24.0-2ubuntu7.19')[0]['installed'])->toBe('1.24.0')
        ->and(SecurityAdvisories::affecting('nginx', 'nginx/1.31.9'))->toBe([])
        ->and(SecurityAdvisories::affecting('nginx', null))->toBe([]);
});

it('answers through the tool on whatever this machine is', function () {
    OpsServer::tool(SecurityTool::class)->assertOk()->assertHasNoErrors()->assertSee('"attention"')->assertSee('"pending_upgrades"')->assertSee('"public_listeners"');

    $names = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($names->has('security'))->toBeTrue()
        ->and($names['security']['annotations']['readOnlyHint'])->toBeTrue();
});

it('can be switched off without touching the other tools', function () {
    config()->set('ops-mcp.security.enabled', false);

    $names = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

    expect($names)->not->toContain('security')->toContain('vitals', 'processes');

    $call = $this->rpc('tools/call', ['name' => 'security', 'arguments' => []]);

    expect($call->getContent())->not->toContain('pending_upgrades')->not->toContain('"versions"');
    expect($call->json('error') !== null || $call->json('result.isError') === true)->toBeTrue();

    OpsServer::tool(SecurityTool::class)->assertHasErrors();
});

it('names the security upgrades when none of them is a watched package', function () {
    // The case that prompted this: a box with 14 security upgrades pending
    // answered with the count and two held Redis packages, neither of them
    // a security one, so nobody could judge the 14 without opening a shell.
    $lines = ['Listing...'];
    $libraries = ['libexpat1', 'libexpat1-dev', 'libsasl2-2', 'libsasl2-modules', 'libsasl2-modules-db', 'libevent-2.1-7t64', 'libevent-core-2.1-7t64', 'rsync', 'zip', 'ca-certificates'];
    foreach ($libraries as $package) {
        $lines[] = "{$package}/noble-updates,noble-security 2.0-1ubuntu0.2 amd64 [upgradable from: 2.0-1ubuntu0.1]";
    }
    $lines[] = 'redis-server/noble 6:8.12.0-1rl1~noble1 amd64 [upgradable from: 6:8.10.3-1rl1~noble1]';
    $lines[] = 'redis-tools/noble 6:8.12.0-1rl1~noble1 amd64 [upgradable from: 6:8.10.3-1rl1~noble1]';

    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir, ['apt list --upgradable' => [true, implode("\n", $lines)."\n", '']]);

    $report = Security::collect($fs, $runner);

    expect($report['pending_upgrades']['total'])->toBe(12)
        ->and($report['pending_upgrades']['security'])->toBe(10)
        ->and(array_column($report['pending_upgrades']['security_packages'], 'package'))->toBe($libraries)
        ->and(array_column($report['pending_upgrades']['notable'], 'package'))->toBe(['redis-server', 'redis-tools'])
        ->and($report['attention'])->toContain('10 security upgrades are pending: libexpat1, libexpat1-dev, libsasl2-2, libsasl2-modules, libsasl2-modules-db, libevent-2.1-7t64, libevent-core-2.1-7t64, rsync and 2 more');
});

it('says one security upgrade is pending, not one upgrades', function () {
    ['fs' => $fs, 'runner' => $runner] = fakeBox($this->logDir, ['apt list --upgradable' => [true, "Listing...\nrsyslog/noble-security 8.2312.0-3ubuntu9.5 amd64 [upgradable from: 8.2312.0-3ubuntu9.4]\n", '']]);

    expect(Security::collect($fs, $runner)['attention'])->toContain('1 security upgrade is pending: rsyslog');
});
