<?php

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/remote.php';

// Live health checks for every website listed in projects. All sites are
// checked at once (curl_multi), at most once a minute however many people
// are looking, and the last STATUS_HISTORY results per site are kept so the
// page can draw a latency trend and an uptime figure from real checks.

const STATUS_TTL = 60;
const STATUS_HISTORY = 40;
const STATUS_CACHE = 'status.json';

/** Public projects that have a website: name => url. */
function status_targets(): array {
    $targets = [];
    foreach (load_data()['projects'] ?? [] as $p) {
        $url = (string) ($p['website'] ?? '');
        if (empty($p['private']) && preg_match('#^https?://#i', $url)) {
            $targets[(string) $p['name']] = $url;
        }
    }
    return $targets;
}

function status_state(int $code): string {
    if ($code >= 200 && $code < 400) return 'up';
    if ($code >= 400 && $code < 500) return 'degraded';
    return 'down';
}

/** The last stored results, without checking anything. */
function status_cached(): array {
    $raw = @file_get_contents(cache_path(STATUS_CACHE));
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : ['checked_at' => 0, 'sites' => []];
}

/** Checks every site now, in parallel. Returns name => [code, ms]. */
function status_probe(array $targets): array {
    $mh = curl_multi_init();
    $handles = [];
    foreach ($targets as $name => $url) {
        $ch = curl_init($url);
        $got = 0;
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; PortfolioStatus/1.0)',
            // Only the start of the page is needed to know it answered.
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$got) {
                $got += strlen($chunk);
                return $got > 65536 ? 0 : strlen($chunk);
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$name] = $ch;
    }

    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $name => $ch) {
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // Time to first byte: how long the server took to start answering.
        $ms = (int) round(curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000);
        $results[$name] = [$code, $code > 0 ? $ms : 0];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}

/**
 * Current status, re-checking the sites when the stored results are older
 * than STATUS_TTL. Only one request checks at a time; any others arriving
 * meanwhile get the stored results rather than starting checks of their own.
 */
function status_current(): array {
    $cached = status_cached();
    $targets = status_targets();
    $fresh = time() - (int) ($cached['checked_at'] ?? 0) < STATUS_TTL;
    $sameSites = array_keys($cached['sites'] ?? []) === array_keys($targets);

    if (($fresh && $sameSites) || !$targets || !function_exists('curl_multi_init')) {
        return status_view($cached, $targets);
    }

    $lock = @fopen(cache_path('status.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return status_view($cached, $targets);
    }

    $now = time();
    $sites = [];
    foreach (status_probe($targets) as $name => [$code, $ms]) {
        $history = $cached['sites'][$name]['history'] ?? [];
        $history[] = [$now, $code, $ms];
        $sites[$name] = ['history' => array_slice($history, -STATUS_HISTORY)];
    }
    $result = ['checked_at' => $now, 'sites' => $sites];
    cache_write(STATUS_CACHE, json_encode($result));

    flock($lock, LOCK_UN);
    fclose($lock);
    return status_view($result, $targets);
}

/** Shapes stored results for display: one entry per target, in data order. */
function status_view(array $stored, array $targets): array {
    $out = [];
    foreach ($targets as $name => $url) {
        $history = $stored['sites'][$name]['history'] ?? [];
        $last = $history ? end($history) : null;
        $ups = count(array_filter($history, fn ($h) => status_state((int) $h[1]) === 'up'));
        $out[] = [
            'name' => $name,
            'url' => $url,
            'host' => preg_replace('#^https?://(www\.)?#i', '', rtrim($url, '/')),
            'code' => $last ? (int) $last[1] : null,
            'ms' => $last ? (int) $last[2] : null,
            'state' => $last ? status_state((int) $last[1]) : 'pending',
            'uptime' => $history ? round($ups / count($history) * 100, 1) : null,
            'checks' => count($history),
            'trend' => array_map(fn ($h) => (int) $h[2], $history),
        ];
    }
    return ['checked_at' => (int) ($stored['checked_at'] ?? 0), 'sites' => $out];
}
