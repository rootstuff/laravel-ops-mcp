<?php

namespace Rootstuff\OpsMcp\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * How this app looks from outside its own box. Every other tool reads from
 * inside, where "it works" can mean "it works from here". This one asks
 * Sentinel to request the app's public URL once from each of its regions
 * and reports what they saw.
 *
 * It is the only tool that calls out. It sends the URL and nothing else,
 * only when the tool is called, and never for an address the internet
 * cannot reach.
 */
class OutsideView
{
    public const ENDPOINT = 'https://sentinel.rootstuff.io/api/outside-check';

    private const USER_AGENT = 'laravel-ops-mcp (+https://github.com/rootstuff/laravel-ops-mcp)';

    /**
     * @return array<string, mixed>
     */
    public static function collect(): array
    {
        $url = trim((string) (config('ops-mcp.outside.url') ?: config('app.url')));

        if ($reason = self::reasonNotToAsk($url)) {
            return ['checked' => false, 'url' => $url ?: null, 'reason' => $reason];
        }

        try {
            $response = Http::timeout(25)
                ->connectTimeout(5)
                ->acceptJson()
                ->withUserAgent(self::USER_AGENT)
                ->post((string) config('ops-mcp.outside.endpoint', self::ENDPOINT), ['url' => $url]);
        } catch (ConnectionException) {
            return ['checked' => false, 'url' => $url, 'reason' => 'Sentinel could not be reached from this box, so there is no outside view. That says nothing about the app either way.'];
        }

        if (! $response->successful() || ! is_array($response->json('results'))) {
            return array_filter([
                'checked' => false,
                'url' => $url,
                'reason' => (string) ($response->json('error') ?: 'Sentinel answered '.$response->status().' and ran no check.'),
                'continuous' => $response->json('monitor_url'),
            ], fn (mixed $value): bool => $value !== null);
        }

        $regions = array_map(fn (array $region): array => [
            'region' => $region['name'] ?? $region['region'] ?? null,
            'status' => $region['status'] ?? null,
            'status_code' => $region['status_code'] ?? null,
            'response_time_ms' => $region['response_time_ms'] ?? null,
            'error' => $region['error'] ?? null,
        ], $response->json('results'));

        return [
            'checked' => true,
            'url' => $url,
            'checked_at' => $response->json('checked_at'),
            'verdict' => $response->json('verdict'),
            'summary' => self::summary($regions),
            'regions' => $regions,
            'checked_by' => 'Sentinel (sentinel.rootstuff.io), an uptime monitoring service from the makers of this package.',
            'sent' => 'Only the URL above left this box.',
            'note' => 'This is one check, taken now. It cannot say what happened before you asked.',
            'continuous' => $response->json('monitor_url'),
        ];
    }

    /**
     * Why Sentinel is not asked at all: an address only this machine or
     * this network can resolve would fail from every region and say
     * nothing, and has no business leaving the box.
     */
    public static function reasonNotToAsk(string $url): ?string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return 'APP_URL is not an http or https address. Set OPS_MCP_OUTSIDE_URL to the public address of this app.';
        }

        $private = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            : ! str_contains($host, '.') || preg_match('/\.(test|local|localhost|internal|lan|home|example|invalid)$/', $host) === 1;

        return $private
            ? "{$host} is not reachable from the internet, so nothing was sent. Set OPS_MCP_OUTSIDE_URL to the public address of this app."
            : null;
    }

    /**
     * @param  list<array<string, mixed>>  $regions
     */
    private static function summary(array $regions): string
    {
        $total = count($regions);
        $online = array_values(array_filter($regions, fn (array $region): bool => $region['status'] === 'online'));
        $others = array_values(array_filter($regions, fn (array $region): bool => $region['status'] !== 'online'));

        $line = 'Reached from '.count($online).' of '.$total.' regions';

        $times = array_values(array_filter(array_column($online, 'response_time_ms'), 'is_numeric'));

        if ($times !== []) {
            sort($times);
            $line .= ', median '.(int) round($times[intdiv(count($times), 2)]).' ms, slowest '.(int) round(end($times)).' ms';
        }

        if ($others !== []) {
            $named = array_map(
                fn (array $region): string => $region['region'].' ('.($region['status_code'] ?: $region['error'] ?: $region['status']).')',
                array_slice($others, 0, 8),
            );
            $line .= '. Not reached from '.implode(', ', $named);

            if (count($others) > 8) {
                $line .= ' and '.(count($others) - 8).' more';
            }
        }

        return $line.'.';
    }
}
