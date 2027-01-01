<?php

require_once __DIR__ . '/ssrf_helper.php';
require_once __DIR__ . '/http_client.php';

/**
 * Parses a user-supplied logo URL into the host/port pair curl will actually
 * connect to. The scheme is normalised before deriving the default port so
 * that e.g. "HTTPS://host/" pins host:443 (what curl uses), not host:80.
 * Returns null when the URL is not a well-formed http(s) URL.
 *
 * @return array{host: string, port: int}|null
 */
function wallos_logo_url_target($url)
{
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $url)) {
        return null;
    }

    $parts = parse_url($url);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    return [
        'host' => $parts['host'],
        'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
    ];
}

/**
 * Downloads a user-supplied logo/icon URL with SSRF protection: each hop
 * (including manually followed redirects) is resolved, rejected if it points
 * at a private/reserved/CGNAT address, and the connection is pinned to the
 * validated address via CURLOPT_RESOLVE.
 *
 * Returns ['success' => true, 'data' => string] on HTTP 200, otherwise
 * ['success' => false, 'error' => 'invalid_url'|'invalid_ip'|'fetch_failed',
 *  'curl_error' => string].
 */
function wallos_fetch_logo_url($url, $maxRedirects = 3)
{
    $currentUrl = $url;

    for ($i = 0; $i <= $maxRedirects; $i++) {
        $target = wallos_logo_url_target($currentUrl);
        if ($target === null) {
            return ['success' => false, 'error' => 'invalid_url', 'curl_error' => ''];
        }

        $host = $target['host'];
        $port = $target['port'];
        $proxyDns = wallos_catalogue_proxy_dns($currentUrl);
        $ip = null;

        if (!$proxyDns) {
            // Remote proxy DNS cannot be pinned to the locally validated IP.
            if (wallos_proxy_uses_remote_dns($currentUrl)) {
                return ['success' => false, 'error' => 'invalid_ip', 'curl_error' => ''];
            }
            $ip = gethostbyname($host);
            if (wallos_ip_is_private_or_reserved($ip)) {
                return ['success' => false, 'error' => 'invalid_ip', 'curl_error' => ''];
            }
        }

        $ch = curl_init($currentUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Wallos/1.0');
        // Redirects are followed manually so every hop is re-validated.
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        if (!$proxyDns) {
            curl_setopt($ch, CURLOPT_RESOLVE, ["{$host}:{$port}:{$ip}"]);
        }
        wallos_configure_proxy($ch, $currentUrl);

        $data = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode >= 300 && $httpCode < 400) {
            $redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            unset($ch);
            if (!$redirectUrl) {
                break;
            }
            $currentUrl = $redirectUrl;
            continue;
        }

        if ($data !== false && $httpCode === 200) {
            unset($ch);
            return ['success' => true, 'data' => $data];
        }

        $error = curl_error($ch);
        unset($ch);
        return ['success' => false, 'error' => 'fetch_failed', 'curl_error' => $error];
    }

    return ['success' => false, 'error' => 'fetch_failed', 'curl_error' => ''];
}
