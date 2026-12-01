<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Rootstuff\OpsMcp\Support\OutsideView;

function sentinelAnswer(array $results, string $verdict = 'up'): array
{
    return [
        'url' => 'https://shop.example.com',
        'checked_at' => '2026-12-01T21:00:00+00:00',
        'verdict' => $verdict,
        'results' => $results,
        'monitor_url' => 'https://sentinel.rootstuff.io/register?utm_source=laravel-ops-mcp',
    ];
}

beforeEach(function () {
    config(['app.url' => 'https://shop.example.com']);
});

it('reports what each region saw and sends only the app url', function () {
    Http::fake([OutsideView::ENDPOINT => Http::response(sentinelAnswer([
        ['region' => 'us-east', 'name' => 'Ashburn', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 120, 'error' => null],
        ['region' => 'eu-central', 'name' => 'Frankfurt', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 310, 'error' => null],
        ['region' => 'ap-south', 'name' => 'Singapore', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 480, 'error' => null],
    ]))]);

    $view = OutsideView::collect();

    expect($view['checked'])->toBeTrue()
        ->and($view['verdict'])->toBe('up')
        ->and($view['summary'])->toBe('Reached from 3 of 3 regions, median 310 ms, slowest 480 ms.')
        ->and($view['regions'][1])->toBe(['region' => 'Frankfurt', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 310, 'error' => null])
        ->and($view['continuous'])->toContain('sentinel.rootstuff.io/register')
        ->and($view['sent'])->toBe('Only the URL above left this box.');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->data() === ['url' => 'https://shop.example.com']
        && str_starts_with($request->header('User-Agent')[0], 'laravel-ops-mcp'));
});

it('names the regions that did not reach the app', function () {
    Http::fake([OutsideView::ENDPOINT => Http::response(sentinelAnswer([
        ['region' => 'us-east', 'name' => 'Ashburn', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 120, 'error' => null],
        ['region' => 'eu-central', 'name' => 'Frankfurt', 'status' => 'offline', 'status_code' => 502, 'response_time_ms' => null, 'error' => null],
        ['region' => 'ap-south', 'name' => 'Singapore', 'status' => 'error', 'status_code' => null, 'response_time_ms' => null, 'error' => 'region_unreachable'],
    ], 'partial'))]);

    expect(OutsideView::collect()['summary'])
        ->toBe('Reached from 1 of 3 regions, median 120 ms, slowest 120 ms. Not reached from Frankfurt (502), Singapore (region_unreachable).');
});

it('prefers the configured public url over APP_URL', function () {
    config(['ops-mcp.outside.url' => 'https://www.example.org/up']);
    Http::fake([OutsideView::ENDPOINT => Http::response(sentinelAnswer([]))]);

    OutsideView::collect();

    Http::assertSent(fn (Request $request): bool => $request->data() === ['url' => 'https://www.example.org/up']);
});

it('sends nothing for an address the internet cannot reach', function (string $url) {
    config(['app.url' => $url]);
    Http::fake();

    $view = OutsideView::collect();

    expect($view['checked'])->toBeFalse()
        ->and($view['reason'])->toContain('OPS_MCP_OUTSIDE_URL');

    Http::assertNothingSent();
})->with([
    'localhost' => ['http://localhost'],
    'a .test domain' => ['https://shop.test'],
    'a bare hostname' => ['http://intranet:8080'],
    'loopback' => ['http://127.0.0.1:8000'],
    'a private address' => ['http://10.0.4.12'],
    'private ipv6' => ['http://[fd00::1]'],
    'not http' => ['ftp://shop.example.com'],
    'empty' => [''],
]);

it('passes on the reason when Sentinel declines the check', function () {
    Http::fake([OutsideView::ENDPOINT => Http::response([
        'error' => 'Daily limit reached for outside checks.',
        'rate_limit_exceeded' => true,
        'monitor_url' => 'https://sentinel.rootstuff.io/register',
    ], 429)]);

    expect(OutsideView::collect())->toBe([
        'checked' => false,
        'url' => 'https://shop.example.com',
        'reason' => 'Daily limit reached for outside checks.',
        'continuous' => 'https://sentinel.rootstuff.io/register',
    ]);
});

it('says so when Sentinel cannot be reached, without blaming the app', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    $view = OutsideView::collect();

    expect($view['checked'])->toBeFalse()
        ->and($view['reason'])->toContain('Sentinel could not be reached');
});

it('answers over the endpoint as a read-only, open-world tool', function () {
    Http::fake([OutsideView::ENDPOINT => Http::response(sentinelAnswer([
        ['region' => 'us-east', 'name' => 'Ashburn', 'status' => 'online', 'status_code' => 200, 'response_time_ms' => 120, 'error' => null],
    ]))]);

    $tool = collect($this->rpc('tools/list')->json('result.tools'))->firstWhere('name', 'outside_view');

    expect($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tool['annotations']['openWorldHint'])->toBeTrue()
        ->and($tool['inputSchema']['properties'] ?? [])->toBeEmpty();

    $call = $this->rpc('tools/call', ['name' => 'outside_view', 'arguments' => []])->assertOk();

    expect(json_decode($call->json('result.content.0.text'), true)['verdict'])->toBe('up');
});

it('disappears, and calls nobody, when switched off', function () {
    config(['ops-mcp.outside.enabled' => false]);
    Http::fake();

    expect(collect($this->rpc('tools/list')->json('result.tools'))->pluck('name'))->not->toContain('outside_view');

    $this->rpc('tools/call', ['name' => 'outside_view', 'arguments' => []]);

    Http::assertNothingSent();
});
