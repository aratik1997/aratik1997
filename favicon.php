<?php
// The current favicon of a website listed in projects: favicon.php?site=<name>
//
// It only serves sites that are in data.json (never an arbitrary URL), so it
// cannot be used as an open proxy. The icon is re-read from the live site
// once the cached copy is older than FAVICON_TTL, and the browser is told to
// re-check on every page open, so a changed favicon shows up on its own.

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/remote.php';

const FAVICON_TTL = 300;          // seconds before the live site is asked again
const FAVICON_MAX_BYTES = 524288; // 512 KB

const FAVICON_TYPES = [
    'image/png', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml',
    'image/jpeg', 'image/gif', 'image/webp',
];

function send_icon(string $body, string $type): void {
    $etag = '"' . sha1($body) . '"';
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    // An SVG opened directly must not be able to run script on this origin.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
    header('Cache-Control: no-cache'); // browser revalidates on every page open
    header('ETag: ' . $etag);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

function fallback_icon(): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#22D3EE" stroke-width="1.8">'
         . '<circle cx="12" cy="12" r="9.5"/><path d="M2.5 12h19M12 2.5c2.8 3 2.8 16 0 19M12 2.5c-2.8 3-2.8 16 0 19"/></svg>';
    send_icon($svg, 'image/svg+xml');
}

/** The image type of some bytes, or null if they are not an allowed image. */
function icon_type(string $body): ?string {
    if ($body === '') {
        return null;
    }
    $head = ltrim(substr($body, 0, 2048));
    if (stripos($head, '<svg') !== false || (str_starts_with($head, '<?xml') && stripos($body, '<svg') !== false)) {
        return 'image/svg+xml';
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '';
    if ($type === 'image/vnd.microsoft.icon') {
        $type = 'image/x-icon';
    }
    return in_array($type, FAVICON_TYPES, true) ? $type : null;
}

/** Icon URLs the page declares, best first, then /favicon.ico at the root. */
function icon_candidates(string $pageUrl, string $html): array {
    $found = [];
    if ($html !== '') {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        $base = $pageUrl;
        foreach ($doc->getElementsByTagName('base') as $b) {
            if ($b->getAttribute('href') !== '') {
                $base = resolve_url($pageUrl, $b->getAttribute('href'));
                break;
            }
        }

        foreach ($doc->getElementsByTagName('link') as $link) {
            $rel = ' ' . strtolower(preg_replace('/\s+/', ' ', $link->getAttribute('rel'))) . ' ';
            $href = trim($link->getAttribute('href'));
            if ($href === '' || !str_contains($rel, 'icon') || str_contains($rel, 'mask-icon')) {
                continue;
            }
            $apple = str_contains($rel, 'apple-touch-icon');
            $isSvg = str_contains(strtolower($link->getAttribute('type')), 'svg') || preg_match('/\.svg(\?|$)/i', $href);

            $size = 0;
            foreach (preg_split('/\s+/', strtolower($link->getAttribute('sizes'))) as $s) {
                if ($s === 'any') {
                    $size = max($size, 256);
                } elseif (preg_match('/^(\d+)x(\d+)$/', $s, $m)) {
                    $size = max($size, (int) $m[1]);
                }
            }
            if ($size === 0) {
                $size = $isSvg ? 256 : ($apple ? 180 : 32);
            }
            // Shown at about 20-40 px, so prefer icons near 64-256 px.
            $score = $size >= 48 && $size <= 256 ? 1000 + $size : min($size, 512);
            if (!$apple) {
                $score += 1; // a site's own "icon" wins a tie
            }
            $found[] = ['url' => resolve_url($base, $href), 'score' => $score];
        }
    }
    usort($found, fn ($a, $b) => $b['score'] <=> $a['score']);

    $urls = array_column($found, 'url');
    $p = parse_url($pageUrl);
    if (!empty($p['host'])) {
        $urls[] = ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . '/favicon.ico';
    }
    return array_values(array_unique($urls));
}

/** Fetches the site's current icon: [bytes, type], or null. */
function fetch_live_icon(string $website): ?array {
    $page = http_get($website, 6, 2097152);
    $html = $page && $page['status'] < 400 ? $page['body'] : '';
    $pageUrl = $page['url'] ?? $website;

    foreach (array_slice(icon_candidates($pageUrl, $html), 0, 4) as $url) {
        if (str_starts_with(strtolower($url), 'data:')) {
            if (preg_match('#^data:([^;,]+)?(;base64)?,(.*)$#is', $url, $m)) {
                $body = !empty($m[2]) ? base64_decode($m[3], true) : rawurldecode($m[3]);
                if ($body !== false && strlen($body) <= FAVICON_MAX_BYTES && ($type = icon_type($body))) {
                    return [$body, $type];
                }
            }
            continue;
        }
        $res = http_get($url, 5, FAVICON_MAX_BYTES);
        if ($res && $res['status'] === 200 && ($type = icon_type($res['body']))) {
            return [$res['body'], $type];
        }
    }
    return null;
}

// --- Which site? Only one listed in data.json. ---
$site = (string) ($_GET['site'] ?? '');
$website = '';
foreach (load_data()['projects'] ?? [] as $p) {
    if (($p['name'] ?? '') === $site && empty($p['private']) && !empty($p['website'])) {
        $website = (string) $p['website'];
        break;
    }
}
if ($website === '' || !preg_match('#^https?://#i', $website)) {
    http_response_code(404);
    fallback_icon();
}

$key = 'favicon-' . sha1($website);
$age = cache_age($key . '.bin');
$cachedBody = @file_get_contents(cache_path($key . '.bin'));
$cachedType = @file_get_contents(cache_path($key . '.type'));

if ($cachedBody !== false && $cachedType && $age !== null && $age < FAVICON_TTL) {
    send_icon($cachedBody, $cachedType);
}

$live = fetch_live_icon($website);
if ($live) {
    cache_write($key . '.bin', $live[0]);
    cache_write($key . '.type', $live[1]);
    send_icon($live[0], $live[1]);
}

// The site could not be reached: keep showing the last icon it had, and
// leave it a minute before trying again.
if ($cachedBody !== false && $cachedType) {
    @touch(cache_path($key . '.bin'), time() - FAVICON_TTL + 60);
    send_icon($cachedBody, $cachedType);
}
fallback_icon();
