<?php
/*
  The shared logo/icon fetcher pins curl to the address it validated with a
  CURLOPT_RESOLVE entry keyed on host:port. The default port used to come from
  a case-sensitive scheme check, so "HTTPS://host/" pinned host:80 while curl
  connected to host:443 unpinned, re-resolving DNS after validation (a DNS
  rebinding bypass of the private-address check).
*/
require_once WALLOS_ROOT . '/includes/logo_fetch.php';

wallos_test('logo fetch pins the port curl actually connects to, whatever the scheme case', function () {
    $cases = [
        'http://host.example/image.png' => 80,
        'HTTP://host.example/image.png' => 80,
        'https://host.example/image.png' => 443,
        'HTTPS://host.example/image.png' => 443,
        'HttpS://host.example/image.png' => 443,
        'HTTPS://host.example:8443/image.png' => 8443,
        'http://host.example:8080/image.png' => 8080,
    ];
    foreach ($cases as $url => $port) {
        $target = wallos_logo_url_target($url);
        assert_true($target !== null, $url . ' is accepted');
        assert_same('host.example', $target['host'], $url . ' host');
        assert_same($port, $target['port'], $url . ' pins port ' . $port);
    }
});

wallos_test('logo fetch refuses non-http(s) and malformed URLs', function () {
    foreach (['ftp://host.example/a.png', 'file:///etc/passwd', 'gopher://host.example/', 'javascript:alert(1)', 'https:///a.png', 'not a url'] as $url) {
        assert_same(null, wallos_logo_url_target($url), $url . ' is refused');
        assert_same('invalid_url', wallos_fetch_logo_url($url)['error'], $url . ' is not fetched');
    }
});

wallos_test('logo fetch refuses private, reserved and CGNAT destinations before connecting', function () {
    foreach (['http://127.0.0.1/a.png', 'HTTPS://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data/',
        'http://10.0.0.1/', 'http://192.168.1.1/', 'http://100.64.0.1/', 'http://localhost/a.png', 'http://[::1]/a.png'] as $url) {
        $result = wallos_fetch_logo_url($url);
        assert_same(false, $result['success'], $url . ' is not fetched');
        assert_same('invalid_ip', $result['error'], $url . ' is refused as a private address');
    }
});

wallos_test('every logo endpoint delegates to the shared fetcher', function () {
    foreach (['endpoints/payments/add.php', 'endpoints/subscription/add.php',
        'api/payment_methods/set_payment_methods.php', 'api/subscriptions/set_subscriptions.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_contains('wallos_fetch_logo_url(', $source, $path . ' uses the shared fetcher');
        assert_not_contains('CURLOPT_RESOLVE', $source, $path . ' does not carry its own pinning copy');
    }
});
