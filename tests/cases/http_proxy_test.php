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

wallos_test('every outbound curl call in the app goes through the proxy settings (#1338)', function () {
    $missing = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(WALLOS_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = $file->getPathname();
        $rel = substr($path, strlen(WALLOS_ROOT) + 1);
        if (substr($path, -4) !== '.php' || preg_match('#^(tests|libs|vendor|\.paperclip-repositories|\.git)/#', $rel)) {
            continue;
        }
        $code = file_get_contents($path);
        if (strpos($code, 'curl_exec(') !== false && strpos($code, 'wallos_configure_proxy') === false) {
            $missing[] = $rel;
        }
    }
    assert_same([], $missing, 'files calling curl_exec without the proxy helper');
});

wallos_test('the proxy is applied from the URL already set on the handle (#1338)', function () {
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => 'socks5h://3proxy:1080', 'all_proxy' => null, 'no_proxy' => null], function () {
        $ch = curl_init('https://discord.com/api/webhooks/1/x');
        wallos_configure_proxy_for($ch);
        assert_same(true, wallos_proxy_for_url(curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)) === 'socks5h://3proxy:1080', 'URL is read back');
    });
});

wallos_test('Discord needs no local DNS behind a proxy, lookalike hosts still do (#1338)', function () {
    require_once WALLOS_ROOT . '/includes/ssrf_helper.php';
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => 'socks5h://3proxy:1080'], function () {
        assert_same(true, wallos_discord_via_proxy('https://discord.com/api/webhooks/1/x'), 'discord.com');
        assert_same(true, wallos_discord_via_proxy('https://ptb.discord.com/api/webhooks/1/x'), 'subdomain');
        assert_same(true, wallos_discord_via_proxy('https://discordapp.com/api/webhooks/1/x'), 'discordapp.com');
        foreach (['https://discord.com.evil.example/x', 'https://notdiscord.com/x', 'https://example.com/x'] as $url) {
            assert_same(false, wallos_discord_via_proxy($url), $url);
        }
    });
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => null], function () {
        assert_same(false, wallos_discord_via_proxy('https://discord.com/api/webhooks/1/x'), 'no proxy, normal validation');
    });
});
