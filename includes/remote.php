<?php

// Fetching from other sites (GitHub's API, the websites listed in projects)
// and caching what comes back. The cache sits under data/, which the
// .htaccess there keeps out of public reach.

define('CACHE_DIR', __DIR__ . '/../data/cache');

/**
 * GET a URL over http(s). Returns ['status', 'body', 'type', 'url'], or null
 * if the request could not be made at all. Redirects are followed, but only
 * to http(s), and the body is capped so a large response cannot fill memory.
 */
function http_get(string $url, int $timeout = 6, int $maxBytes = 1048576, array $headers = []): ?array {
    if (!preg_match('#^https?://#i', $url) || !function_exists('curl_init')) {
        return null;
    }

    $body = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; PortfolioSite/1.0)',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
            $body .= $chunk;
            // Returning a short length aborts the transfer once over the cap.
            return strlen($body) > $maxBytes ? 0 : strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $final = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    if ($ok === false || strlen($body) > $maxBytes) {
        return null;
    }
    return ['status' => $status, 'body' => $body, 'type' => $type, 'url' => $final ?: $url];
}

function cache_path(string $name): string {
    if (!is_dir(CACHE_DIR)) {
        @mkdir(CACHE_DIR, 0755, true);
    }
    return CACHE_DIR . '/' . $name;
}

/** Writes via a temp file and rename, so a reader never sees half a file. */
function cache_write(string $name, string $contents): void {
    $path = cache_path($name);
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $contents) !== false) {
        @rename($tmp, $path);
    }
}

/** Seconds since a cache file was written, or null if there is none. */
function cache_age(string $name): ?int {
    $path = cache_path($name);
    return is_file($path) ? time() - (int) filemtime($path) : null;
}

/** Resolves a possibly relative URL against the page it was found on. */
function resolve_url(string $base, string $ref): string {
    $ref = trim($ref);
    if ($ref === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref)) {
        return $ref; // already absolute (or data:, which the caller handles)
    }
    $b = parse_url($base);
    $scheme = $b['scheme'] ?? 'https';
    $origin = $scheme . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($ref, '//')) {
        return $scheme . ':' . $ref;
    }
    if (str_starts_with($ref, '/')) {
        return $origin . $ref;
    }
    $path = $b['path'] ?? '/';
    $dir = str_ends_with($path, '/') ? $path : (dirname($path) === '/' || dirname($path) === '\\' ? '/' : dirname($path) . '/');

    // Collapse ./ and ../ segments.
    $parts = [];
    foreach (explode('/', $dir . $ref) as $seg) {
        if ($seg === '..') {
            array_pop($parts);
        } elseif ($seg !== '.') {
            $parts[] = $seg;
        }
    }
    return $origin . '/' . ltrim(implode('/', $parts), '/');
}
