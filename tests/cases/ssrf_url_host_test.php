<?php
require_once WALLOS_ROOT . '/includes/ssrf_helper.php';

wallos_test('a URL host that curl would decode into another name is refused', function () {
    $encoded = [
        'http://%6cocalhost/hook',
        "http://\u{FF4C}ocalhost/hook",
        "http://localhost\u{3002}/hook",
        'http://localhost%2e/hook',
    ];
    foreach ($encoded as $url) {
        assert_same(false, wallos_url_host_is_literal(parse_url($url, PHP_URL_HOST)), 'refused: ' . $url);
        assert_same(false, is_url_safe_for_ssrf($url, null, 1), 'not delivered: ' . $url);
        assert_same(false, validate_oidc_endpoint_url($url, null), 'not used for OIDC: ' . $url);
    }
});

wallos_test('ordinary host names and addresses are still accepted', function () {
    foreach (['discord.com', 'my_gotify', 'ntfy.lan.', 'xn--bcher-kva.example', '10.0.0.1', '[2001:db8::1]'] as $host) {
        assert_same(true, wallos_url_host_is_literal($host), 'accepted: ' . $host);
    }
});
