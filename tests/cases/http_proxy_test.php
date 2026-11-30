<?php
require_once WALLOS_ROOT . '/includes/http_client.php';
function http_proxy_with_env($values, $body)
{
    $previous = [];
    foreach ($values as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === null ? $name : $name . '=' . $value);
    }
    try { $body(); } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
}
wallos_test('proxy selection respects URL scheme and ignores request-injected uppercase variables (#1327)', function () {
    http_proxy_with_env(['http_proxy'=>null, 'https_proxy'=>null, 'all_proxy'=>null,
        'HTTP_PROXY'=>'http://attacker:8888', 'HTTPS_PROXY'=>'http://attacker:8888'], function () {
        assert_same('', wallos_proxy_for_url('http://example.com/'), 'uppercase HTTP_PROXY ignored');
        assert_same('', wallos_proxy_for_url('https://example.com/'), 'uppercase proxy ignored');
        putenv('all_proxy=socks5h://proxy:1080');
        assert_same('socks5h://proxy:1080', wallos_proxy_for_url('https://example.com/'), 'remote DNS SOCKS supported');
        putenv('http_proxy=http://proxy:3128');
        assert_same('http://proxy:3128', wallos_proxy_for_url('http://example.com/'), 'HTTP uses HTTP proxy');
        putenv('https_proxy=http://secure-proxy:3128');
        assert_same('http://secure-proxy:3128', wallos_proxy_for_url('https://example.com/'), 'HTTPS has its own proxy');
        assert_same(true, wallos_catalogue_proxy_dns('https://cdn.jsdelivr.net/gh/selfhst/icons/png/test.png'), 'catalogue supports proxy DNS');
        foreach (['https://127.0.0.1/a.png','https://cdn.jsdelivr.net.attacker.com/a.png',
            'http://cdn.jsdelivr.net/a.png', 'https://cdn.jsdelivr.net:444/a.png', 'https://example.com/logo.png'] as $url) {
            assert_same(false, wallos_catalogue_proxy_dns($url), 'arbitrary destinations keep IP validation');
        }
    });
});
