<?php

namespace Rootstuff\OpsMcp\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Rootstuff\OpsMcp\Support\Security;

#[IsReadOnly]
#[Name('security')]
#[Title('Security')]
#[Description('What this box runs and what it is behind on, for answering "are we exposed to today\'s CVE?" without SSH. Reports the OS and kernel; the versions of nginx, PHP, OpenSSL, OpenSSH, Redis, MySQL and Node with their installed package strings and which of those packages are on hold; where the nginx package comes from with its installed and candidate versions; the upgrades apt already knows about, with every one from a -security pocket named (security_packages) and the other notable packages listed; whether a reboot is owed and which packages ask for it; when apt last refreshed its index; whether unattended upgrades are on; which nginx site files enable HTTP/2; and the TCP sockets listening on a non-loopback address, with an attention line when one is a data store port (MySQL, PostgreSQL, Redis, memcached, MongoDB, Elasticsearch). `attention` at the top is the short list of what needs doing. These are facts, not verdicts: no advisory list is built in, so compare the versions with the advisory yourself, and remember a distribution build can carry a backported fix under an older upstream number (the package string is there for that). An old package index means the pending list is understated, however empty it looks. It reads cached apt data without root and changes nothing. The apt parts are Debian and Ubuntu only and come back null elsewhere; HTTP/2 detection sees only the site files the app user can read; `notes` says what could not be read.')]
class SecurityTool extends Tool
{
    /**
     * Versions and open ports are reconnaissance if a token leaks, so this
     * one tool can be switched off: `ops-mcp.security.enabled`.
     */
    public function shouldRegister(): bool
    {
        return (bool) config('ops-mcp.security.enabled', true);
    }

    public function handle(Request $request): Response
    {
        if (! $this->shouldRegister()) {
            return Response::error('The security tool is disabled on this app (ops-mcp.security.enabled).');
        }

        return Response::json(Security::collect());
    }
}
