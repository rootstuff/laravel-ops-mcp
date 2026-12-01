<?php

namespace Rootstuff\OpsMcp\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Rootstuff\OpsMcp\Mcp\Tools\ConfigSanityTool;
use Rootstuff\OpsMcp\Mcp\Tools\FailedJobsTool;
use Rootstuff\OpsMcp\Mcp\Tools\ListLogsTool;
use Rootstuff\OpsMcp\Mcp\Tools\OutsideViewTool;
use Rootstuff\OpsMcp\Mcp\Tools\ProcessesTool;
use Rootstuff\OpsMcp\Mcp\Tools\QueueStatusTool;
use Rootstuff\OpsMcp\Mcp\Tools\SchedulerTool;
use Rootstuff\OpsMcp\Mcp\Tools\SecurityTool;
use Rootstuff\OpsMcp\Mcp\Tools\TailLogTool;
use Rootstuff\OpsMcp\Mcp\Tools\VitalsTool;

/**
 * Read-only operations tools for one Laravel application. Everything here
 * reads through the app itself: it answers what the logs say, what the
 * queues hold, what failed, what the scheduler did, how the box feels and
 * what it runs. One tool, outside_view, asks Sentinel how the app looks from
 * outside the box.
 * It cannot answer for an app that is down.
 */
#[Name('Laravel Ops')]
#[Version('1.1.0')]
#[Instructions('Read-only operations tools for this Laravel application, meant to replace "ssh in and look". Start with config_sanity for a quick verdict on the setup, vitals for the box and the running release, processes for this app\'s long-running processes (Horizon, queue workers, SSR) with their age, release and listening ports, then tail_log (with grep) for what the app logged, failed_jobs for what the queue dropped, queue_status for backlog and workers (and Horizon supervisors, with starved queues), and scheduler for whether cron is ticking and when each task last ran. security answers "are we exposed?": the versions the box runs, the upgrades apt has pending, whether a reboot is owed, how old the package index is and what listens publicly, as facts for you to judge against the advisory (it may be switched off). outside_view is the other half: it asks Sentinel to request this app\'s public URL from several regions right now, so you can tell an app that is broken from one that is healthy behind a DNS, certificate or network fault (it is the one tool that calls out, sends only that URL, and may be switched off). Every other tool reads through the application itself and nothing takes a path or a command: if the app is down, this server is down with it. Output is redacted; still treat it as production data.')]
class OpsServer extends Server
{
    protected array $tools = [
        ConfigSanityTool::class,
        VitalsTool::class,
        TailLogTool::class,
        ListLogsTool::class,
        ProcessesTool::class,
        FailedJobsTool::class,
        QueueStatusTool::class,
        SchedulerTool::class,
        SecurityTool::class,
        OutsideViewTool::class,
    ];
}
