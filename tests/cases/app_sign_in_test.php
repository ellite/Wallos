<?php
require_once __DIR__ . '/api_bridge_test.php';

/**
 * Goes through app_login.php as a browser signed in as bob would.
 *
 * @return string Where the browser is sent after answering.
 */
function wallos_app_browser($challenge, $answer, $token = null)
{
    $app = wallos_http_app();
    copy(WALLOS_ROOT . '/app_login.php', $app['root'] . '/app_login.php');
    // Stored as a digest; the browser holds the token.
    $app['db']->exec("DELETE FROM login_tokens; INSERT INTO login_tokens (user_id, token) VALUES (2, '" . hash('sha256', 'remembered') . "')");
    $cookies = ['wallos_login' => 'bob|remembered|1'];

    $send = function ($path, array $options = []) use (&$cookies) {
        $pairs = [];
        foreach ($cookies as $name => $value) {
            $pairs[] = "$name=$value";
        }
        [, $headers] = $result = wallos_http_call($path, $options + ['headers' => ['Cookie: ' . implode('; ', $pairs)]]);
        preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $headers, $set, PREG_SET_ORDER);
        foreach ($set as $cookie) {
            $cookies[$cookie[1]] = $cookie[2];
        }

        return $result;
    };

    $url = wallos_http_app()['url'] . "app_login.php?challenge=$challenge&state=state-1234";
    $page = curl_init($url);
    curl_setopt_array($page, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => 'wallos_login=bob|remembered|1']);
    $response = (string) curl_exec($page);
    preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $response, $set, PREG_SET_ORDER);
    foreach ($set as $cookie) {
        $cookies[$cookie[1]] = $cookie[2];
    }
    assert_true(strpos($response, 'name="allow"') !== false, 'asks before handing anything out');
    preg_match('/name="csrf_token" value="([^"]+)"/', $response, $csrf);

    [, $headers] = $send('app_login.php', ['form' => http_build_query(['csrf_token' => $token ?? $csrf[1], $answer => '1'])]);
    preg_match('/^Location: (\S+)/mi', $headers, $location);

    return $location[1] ?? '';
}

function wallos_app_exchange($location, $verifier)
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    [$response] = wallos_http_call('api/users/app_token.php', ['json' => ['code' => $query['code'] ?? '', 'verifier' => $verifier]]);

    return $response;
}

wallos_test('app sign-in: a code from the browser buys the key once, with the secret only', function () {
    require_once WALLOS_ROOT . '/includes/app_sign_in.php';
    $verifier = 'verifier-verifier-verifier-verifier-verifier';
    $challenge = wallos_base64url(hash('sha256', $verifier, true));

    $location = wallos_app_browser($challenge, 'allow');
    assert_true(strpos($location, 'wallos://auth?code=') === 0, 'sent back to the app: ' . $location);
    assert_true(strpos($location, 'state=state-1234') !== false, 'with the state');
    assert_same('key-bob', wallos_app_exchange($location, $verifier)['api_key'] ?? null, 'key for the code and secret');
    assert_same('invalid_code', wallos_app_exchange($location, $verifier)['code'] ?? null, 'a code works once');

    $location = wallos_app_browser($challenge, 'allow');
    assert_same('invalid_code', wallos_app_exchange($location, 'someone-else')['code'] ?? null, 'wrong secret');
    assert_same('invalid_code', wallos_app_exchange($location, $verifier)['code'] ?? null, 'and the code is spent');

    $location = wallos_app_browser($challenge, 'allow');
    wallos_http_app()['db']->exec('UPDATE app_sign_in_codes SET expires_at = 1');
    assert_same('invalid_code', wallos_app_exchange($location, $verifier)['code'] ?? null, 'expired');

    assert_same('wallos://auth?error=cancelled&state=state-1234', wallos_app_browser($challenge, 'cancel'), 'cancelled');
    assert_same('app_login.php', wallos_app_browser($challenge, 'allow', 'forged'), 'a forged form gets no code');
});

wallos_test('app sign-in: the login options say what the login page shows', function () {
    [$response] = wallos_http_call('api/users/login_options.php');
    assert_same(true, $response['password_login'] ?? null, 'password');
    assert_same(null, $response['sso_name'] ?? null, 'no provider configured');
});
