<?php

namespace Rootstuff\OpsMcp\Support;

/**
 * Checks an installed version against the advisories you pinned in
 * `ops-mcp.security.advisories`. The list is empty unless you fill it: the
 * package ships no advisories of its own, because a list in a public
 * package is stale by its next release.
 *
 * `fixed` maps a release branch (major.minor) to the first version on that
 * branch that carries the fix. A version on a listed branch is affected
 * when it is below that branch's fix. A version on a branch older than
 * every listed one is affected, with the oldest listed fix as the nearest.
 * A version on any other unlisted branch is taken as not affected.
 *
 * The comparison is against upstream version numbers. A distribution build
 * can carry a backported fix under an older number, so a hit is "below the
 * upstream fix", not proof.
 */
final class SecurityAdvisories
{
    /**
     * The advisories that apply to this version of this software.
     *
     * @return list<array{id: string, software: string, published: ?string, summary: string, installed: string, fixed_in: ?string, workaround: ?string, url: ?string}>
     */
    public static function affecting(string $software, ?string $version): array
    {
        $installed = self::numeric($version);

        if ($installed === null) {
            return [];
        }

        $hits = [];

        foreach ((array) config('ops-mcp.security.advisories', []) as $advisory) {
            if (! is_array($advisory) || ($advisory['software'] ?? null) !== $software || ! isset($advisory['id'])) {
                continue;
            }

            $verdict = self::verdict($installed, array_map('strval', (array) ($advisory['fixed'] ?? [])));

            if (! $verdict['affected']) {
                continue;
            }

            $hits[] = [
                'id' => (string) $advisory['id'],
                'software' => $software,
                'published' => $advisory['published'] ?? null,
                'summary' => (string) ($advisory['summary'] ?? ''),
                'installed' => $installed,
                'fixed_in' => $verdict['fixed_in'],
                'workaround' => $advisory['workaround'] ?? null,
                'url' => $advisory['url'] ?? null,
            ];
        }

        return $hits;
    }

    /**
     * How many advisories are pinned for any software.
     */
    public static function configured(): int
    {
        return count((array) config('ops-mcp.security.advisories', []));
    }

    /**
     * @param  array<int|string, string>  $fixed  Branch (major.minor) to the first fixed version on it.
     * @return array{affected: bool, fixed_in: ?string}
     */
    public static function verdict(string $installed, array $fixed): array
    {
        if ($fixed === []) {
            return ['affected' => false, 'fixed_in' => null];
        }

        $branch = self::branch($installed);

        if (isset($fixed[$branch])) {
            return ['affected' => version_compare($installed, $fixed[$branch], '<'), 'fixed_in' => $fixed[$branch]];
        }

        $branches = array_map('strval', array_keys($fixed));
        usort($branches, 'version_compare');

        // Older than every branch that got a fix: affected, and the nearest
        // fix is on the oldest fixed branch.
        if (version_compare($branch, $branches[0], '<')) {
            return ['affected' => true, 'fixed_in' => $fixed[$branches[0]]];
        }

        return ['affected' => false, 'fixed_in' => null];
    }

    /**
     * The dotted number at the front of a version or package string:
     * "nginx/1.29.3" and "1.24.0-2ubuntu7.19" give 1.29.3 and 1.24.0.
     */
    public static function numeric(?string $version): ?string
    {
        return preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string) $version, $m) === 1 ? $m[1] : null;
    }

    private static function branch(string $version): string
    {
        $parts = explode('.', $version);

        return $parts[0].'.'.($parts[1] ?? '0');
    }
}
