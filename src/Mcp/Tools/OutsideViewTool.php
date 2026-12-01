<?php

namespace Rootstuff\OpsMcp\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Rootstuff\OpsMcp\Support\OutsideView;

#[IsReadOnly]
#[IsOpenWorld]
#[Name('outside_view')]
#[Title('Outside view')]
#[Description('How this app looks from outside its own box, right now. Every other tool here reads from inside, where a healthy answer can still mean "it works from here". This one asks Sentinel (sentinel.rootstuff.io, an uptime monitoring service from the makers of this package) to request the app\'s public URL once from each of its regions, and returns a verdict (up, down, partial, refused, unknown), a one-line summary, and per region the status, HTTP status code and response time. Use it with the inside tools to tell "the app is broken" from "the app is fine and something in front of it is not": healthy logs and a down verdict point at DNS, the certificate, a firewall or the network; a 403 from every region is a bot rule answering, not an outage. It takes no arguments and only ever checks this app\'s own URL (APP_URL, or OPS_MCP_OUTSIDE_URL when set). It is the one tool that calls out: it sends that URL and nothing else, needs no account, and sends nothing when the URL is local or private. It is a single check, so it cannot say what happened before you asked; `continuous` is where a monitor that keeps the history is set up. Sentinel limits how often one box or one site is checked per day. `checked: false` comes with the reason. It may be switched off.')]
class OutsideViewTool extends Tool
{
    /**
     * The one tool that leaves the box, so it has its own switch:
     * `ops-mcp.outside.enabled`.
     */
    public function shouldRegister(): bool
    {
        return (bool) config('ops-mcp.outside.enabled', true);
    }

    public function handle(Request $request): Response
    {
        if (! $this->shouldRegister()) {
            return Response::error('The outside_view tool is disabled on this app (ops-mcp.outside.enabled).');
        }

        return Response::json(OutsideView::collect());
    }
}
