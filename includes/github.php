<?php

require_once __DIR__ . '/remote.php';

// How long a fetched repo list is reused before asking GitHub again. GitHub
// allows 60 unauthenticated API calls an hour per server IP, and on shared
// hosting other sites may share that IP, so this stays well under it.
const GITHUB_CACHE_TTL = 900;

/** The username from a profile URL such as https://github.com/aratik1997. */
function github_username(?string $profileUrl): ?string {
    if (!$profileUrl || !preg_match('#github\.com/([A-Za-z0-9-]{1,39})/?#i', $profileUrl, $m)) {
        return null;
    }
    return $m[1];
}

/**
 * The user's public, non-fork repositories, most recently pushed first.
 * Served from cache while fresh. If GitHub cannot be reached the last good
 * list is used, so the section never goes blank because of a hiccup.
 */
function github_public_repos(string $user): array {
    $name = 'github-' . strtolower($user) . '.json';
    $cachedRaw = @file_get_contents(cache_path($name));
    $cached = $cachedRaw !== false ? (json_decode($cachedRaw, true) ?: []) : [];
    $age = cache_age($name);

    if ($cached && $age !== null && $age < GITHUB_CACHE_TTL) {
        return $cached;
    }
    // GitHub refused recently (usually the shared server IP's rate limit):
    // don't ask again on every page view. Visitors' browsers fetch the list
    // themselves anyway, so this copy is only the first paint and fallback.
    $failAge = cache_age($name . '.fail');
    if ($failAge !== null && $failAge < 300) {
        return $cached;
    }

    $res = http_get(
        'https://api.github.com/users/' . rawurlencode($user) . '/repos?type=owner&sort=pushed&per_page=100',
        6,
        2097152,
        ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']
    );
    $list = $res && $res['status'] === 200 ? json_decode($res['body'], true) : null;

    if (!is_array($list)) {
        cache_write($name . '.fail', (string) ($res['status'] ?? 0));
        return $cached; // the last good list, possibly empty
    }

    $repos = [];
    foreach ($list as $r) {
        if (!is_array($r) || !empty($r['fork']) || !empty($r['private']) || !empty($r['archived'])) {
            continue;
        }
        $repos[] = [
            'name' => (string) ($r['name'] ?? ''),
            'description' => (string) ($r['description'] ?? ''),
            'language' => (string) ($r['language'] ?? ''),
            'stars' => (int) ($r['stargazers_count'] ?? 0),
            'forks' => (int) ($r['forks_count'] ?? 0),
            'url' => (string) ($r['html_url'] ?? ''),
            'homepage' => (string) ($r['homepage'] ?? ''),
            'pushed_at' => (string) ($r['pushed_at'] ?? ''),
        ];
    }
    usort($repos, fn ($a, $b) => strcmp($b['pushed_at'], $a['pushed_at']));

    cache_write($name, json_encode($repos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $repos;
}

/** "3 days ago" style text for an ISO timestamp. */
function time_ago(string $iso): string {
    $t = strtotime($iso);
    if (!$t) {
        return '';
    }
    $d = max(0, time() - $t);
    foreach ([[31536000, 'year'], [2592000, 'month'], [604800, 'week'], [86400, 'day'], [3600, 'hour'], [60, 'minute']] as [$secs, $unit]) {
        if ($d >= $secs) {
            $n = intdiv($d, $secs);
            return $n . ' ' . $unit . ($n === 1 ? '' : 's') . ' ago';
        }
    }
    return 'just now';
}
