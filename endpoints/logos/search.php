<?php
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/connect_endpoint.php';

header('Content-Type: application/json');

// Both searches make the server fetch from a third party on the caller's
// behalf, so they are for signed-in users only.
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    http_response_code(401);
    echo json_encode(['error' => 'Session expired.']);
    exit;
}

// The search may wait on several remote hosts. Release the session lock so
// navigation and other searches from this browser can proceed meanwhile.
session_write_close();

if (isset($_GET['search'])) {
    $searchTerm = urlencode($_GET['search'] . " logo");

    function applyProxy($ch) {
        // Only the lowercase POSIX-style proxy env vars are honored here.
        // The uppercase HTTP_PROXY/HTTPS_PROXY/ALL_PROXY variants must never
        // be trusted: under common nginx+php-fpm setups, a client-supplied
        // "Proxy:" request header is forwarded as the HTTP_PROXY environment
        // variable (the "httpoxy" vulnerability class), which would let any
        // caller of this endpoint redirect the outbound request through an
        // attacker-controlled proxy and bypass the IP-pinning/private-IP
        // checks below.
        $proxy = getenv('https_proxy')
            ?: getenv('http_proxy')
            ?: getenv('all_proxy')
            ?: null;

        if ($proxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
            return true;
        }
        return false;
    }


    function curlGet($url, $headers = []) {
        $allowedHosts = ['duckduckgo.com', 'search.brave.com'];

        // Redirects are followed by hand, never by libcurl: the host allowlist
        // and the private-range check have to hold for every hop, not only for
        // the first URL, or an allowed host's redirect could point the server
        // at an internal address.
        for ($hop = 0; $hop <= 3; $hop++) {
            $parts = parse_url($url);
            $host = $parts['host'] ?? '';
            if (($parts['scheme'] ?? '') !== 'https' || !in_array($host, $allowedHosts, true)) {
                return null;
            }
            $port = $parts['port'] ?? 443;

            $ip = gethostbyname($host);
            $is_private = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                          || is_cgnat_ip($ip);
            if ($is_private) {
                return null;
            }

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
            if (!empty($headers)) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RESOLVE, ["{$host}:{$port}:{$ip}"]);

            if (!applyProxy($ch)) {
                curl_setopt($ch, CURLOPT_PROXY, '');
                curl_setopt($ch, CURLOPT_NOPROXY, '*');
            }
            $response = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            unset($ch);

            if ($status >= 300 && $status < 400 && $redirect) {
                $url = $redirect;
                continue;
            }
            return $response ?: null;
        }
        return null;
    }

    function getVqdToken($query) {
        $html = curlGet("https://duckduckgo.com/?q={$query}&ia=images");
        if ($html && preg_match('/vqd="?([\d-]+)"?/', $html, $matches)) {
            return $matches[1];
        }
        return null;
    }

    function fetchDDGImages($query, $vqd) {
        // Ask DuckDuckGo specifically for transparent PNGs. The transparent
        // colour filter alone can still return JPEG/WebP thumbnails or source
        // images with an opaque background.
        $params = http_build_query([
            'l'   => 'us-en',
            'o'   => 'json',
            'q'   => urldecode($query),
            'vqd' => $vqd,
            'f'   => ',,transparent,Wide,',
            'p'   => '1',
        ]);

        $response = curlGet("https://duckduckgo.com/i.js?{$params}", [
            'Accept: application/json',
            'Referer: https://duckduckgo.com/',
        ]);

        if (!$response) return null;

        $data = json_decode($response, true);
        if (!isset($data['results']) || empty($data['results'])) return null;

        $pngResults = [];
        $otherResults = [];
        foreach ($data['results'] as $row) {
            $result = [
                'thumbnail' => $row['thumbnail'] ?? $row['image'] ?? null,
                'image'     => $row['image'] ?? null,
                'width'     => $row['width'] ?? null,
                'height'    => $row['height'] ?? null,
            ];

            $imagePath = parse_url($result['image'] ?? '', PHP_URL_PATH) ?? '';
            if (strtolower(pathinfo($imagePath, PATHINFO_EXTENSION)) === 'png') {
                $pngResults[] = $result;
            } else {
                $otherResults[] = $result;
            }
        }

        // Keep DuckDuckGo's relevance order within each group, but always put
        // confirmed PNG source URLs first.
        return array_merge($pngResults, $otherResults);
    }

    function searchDDGImages($query) {
        $vqd = getVqdToken($query);
        return $vqd ? fetchDDGImages($query, $vqd) : null;
    }

    function fetchBraveImages($query) {
    $url = "https://search.brave.com/images?q={$query}";
    $html = curlGet($url, [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.5',
        'Referer: https://search.brave.com/',
    ]);

    if (!$html) return null;

    // Brave renders results client-side now, so there are no <img> tags to parse.
    // The image proxy URLs are still embedded in the page's JS payload.
    if (!preg_match_all('~https://imgs\.search\.brave\.com/[A-Za-z0-9_-]+/rs:fit:[0-9:]+/[^"\'\\\\\s]+~', $html, $matches)) {
        return null;
    }

    $imageUrls = [];
    foreach (array_unique($matches[0]) as $src) {
        // Skip favicon-sized proxy entries (rs:fit:WIDTH:HEIGHT:...)
        if (preg_match('~/rs:fit:(\d+):(\d+)~', $src, $fit)) {
            $largestSide = max((int) $fit[1], (int) $fit[2]);
            if ($largestSide > 0 && $largestSide <= 64) {
                continue;
            }
        }
        $imageUrls[] = $src;
    }

    $imageUrls = array_slice($imageUrls, 0, 30);

    return !empty($imageUrls) ? $imageUrls : null;
}

    // --- Main flow ---

    // source=duckduckgo or source=brave queries a single engine (used by the
    // parallel search sections); without it the original fallback chain runs.
    $source = $_GET['source'] ?? 'all';

    header('Content-Type: application/json');

    // Cache successful responses: repeat searches are common while filling the
    // form, and both engines rate-limit aggressively (Brave after ~2 requests).
    $cacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'wallos-logo-search-v2-' . md5($source . '|' . strtolower(urldecode($searchTerm))) . '.json';
    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 3600) {
        echo file_get_contents($cacheFile);
        exit;
    }

    $results = null;

    if ($source === 'duckduckgo' || $source === 'all') {
        // Prefer transparent PNG sources, but never let the stricter query
        // break logo search entirely when DuckDuckGo rejects or limits it.
        $pngSearchTerm = urlencode(urldecode($searchTerm) . ' filetype:png');
        $results = searchDDGImages($pngSearchTerm);
        if (!$results) {
            $results = searchDDGImages($searchTerm);
        }

        if ($results) {
            usort($results, function ($a, $b) {
                $extension = function ($result) {
                    $path = parse_url($result['image'] ?? '', PHP_URL_PATH) ?? '';
                    return strtolower(pathinfo($path, PATHINFO_EXTENSION));
                };
                return ($extension($b) === 'png') <=> ($extension($a) === 'png');
            });
        }
    }

    if (!$results && ($source === 'brave' || $source === 'all')) {
        $braveUrls = fetchBraveImages($searchTerm);
        if ($braveUrls) {
            $results = array_map(function($url) {
                return [
                    'thumbnail' => $url,
                    'image'     => $url,
                    'width'     => null,
                    'height'    => null,
                ];
            }, $braveUrls);
        }
    }

    if ($results) {
        $payload = json_encode(['results' => $results]);
        file_put_contents($cacheFile, $payload);
        echo $payload;
    } elseif ($source === 'brave') {
        echo json_encode(['error' => 'Brave returned no results or rate-limited the request. Try again in a minute.']);
    } elseif ($source === 'duckduckgo') {
        echo json_encode(['error' => 'DuckDuckGo returned no results or rate-limited the request.']);
    } else {
        echo json_encode(['error' => 'Failed to fetch images from both DuckDuckGo and Brave.']);
    }

} else {
    echo json_encode(['error' => 'Invalid request.']);
}
?>
