<?php

require_once __DIR__ . '/http_client.php';

/**
 * Resolves the ServerChan API endpoint URL for a given SendKey.
 *
 * Routing rules (matching serverchan-sdk 1.2.0):
 *  - Trim surrounding whitespace first.
 *  - Keys starting with "scx-" (case-sensitive): ServerChan Max
 *      Must match ^scx-([1-9][0-9]{0,19})-(.+)$ -> https://<uid>.max.ft07.com/<sendkey>.send
 *      Invalid scx- keys throw InvalidArgumentException (never fall back to Turbo).
 *  - Keys starting with "sctp": ServerChan 3
 *      Must match ^sctp(\d+)t -> https://<uid>.push.ft07.com/send/<sendkey>.send
 *      Invalid sctp keys throw InvalidArgumentException (never fall back to Turbo).
 *  - Otherwise: ServerChan Turbo
 *      https://sctapi.ftqq.com/<sendkey>.send
 *
 * @param string $sendkey
 * @return string
 * @throws InvalidArgumentException
 */
function serverchan_build_url($sendkey)
{
    $key = trim((string) $sendkey);
    if ($key === '') {
        throw new InvalidArgumentException('ServerChan SendKey must not be empty.');
    }

    if (strpos($key, 'scx-') === 0) {
        if (preg_match('/^scx-([1-9][0-9]{0,19})-(.+)\z/', $key, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid ServerChan Max SendKey format.');
        }

        return "https://{$matches[1]}.max.ft07.com/{$key}.send";
    }

    if (strpos($key, 'sctp') === 0) {
        if (preg_match('/^sctp(\d+)t/', $key, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid ServerChan 3 SendKey format.');
        }

        return "https://{$matches[1]}.push.ft07.com/send/{$key}.send";
    }

    return "https://sctapi.ftqq.com/{$key}.send";
}

/**
 * Removes any occurrence of the SendKey from an error message before logging or returning it.
 *
 * @param string $message
 * @param string $sendkey
 * @return string
 */
function serverchan_sanitize_error($message, $sendkey)
{
    $sanitized = (string) $message;
    $trimmed = trim((string) $sendkey);
    if ($trimmed !== '') {
        $sanitized = str_replace($trimmed, '[REDACTED]', $sanitized);
    }

    return $sanitized;
}

/**
 * Default cURL HTTP POST transport for ServerChan requests.
 *
 * @param string $url
 * @param array  $headers
 * @param string $postdata
 * @return array{body: string|false, http_code: int, error: string}
 */
function serverchan_http_post($url, array $headers, $postdata)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $postdata);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    wallos_configure_proxy($ch, $url);

    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = $body === false ? curl_error($ch) : '';
    unset($ch);

    return [
        'body' => $body,
        'http_code' => $httpCode,
        'error' => $error,
    ];
}

/**
 * Sends a notification via ServerChan (Max, ServerChan 3, or Turbo).
 *
 * @param string        $title
 * @param string        $desp
 * @param string        $sendkey
 * @param callable|null $transport Optional HTTP transport for testing.
 * @return array{ok: bool, http_code: int, body: string, error: string}
 * @throws InvalidArgumentException When the SendKey is empty or malformed.
 */
function serverchan_send($title, $desp, $sendkey, $transport = null)
{
    $url = serverchan_build_url($sendkey);
    $postdata = http_build_query([
        'text' => (string) $title,
        'desp' => (string) $desp,
    ]);
    $headers = [
        'Content-Type: application/x-www-form-urlencoded',
    ];

    $result = $transport !== null
        ? $transport($url, $headers, $postdata)
        : serverchan_http_post($url, $headers, $postdata);

    $body = $result['body'] ?? false;
    $httpCode = (int) ($result['http_code'] ?? 0);
    $error = (string) ($result['error'] ?? '');

    if ($body === false || $httpCode >= 400) {
        $errorMessage = $body === false
            ? serverchan_sanitize_error($error, $sendkey)
            : (string) $httpCode;

        return [
            'ok' => false,
            'http_code' => $httpCode,
            'body' => $body === false ? '' : (string) $body,
            'error' => $errorMessage,
        ];
    }

    return [
        'ok' => true,
        'http_code' => $httpCode,
        'body' => (string) $body,
        'error' => '',
    ];
}
