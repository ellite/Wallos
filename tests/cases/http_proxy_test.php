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

wallos_test('remote DNS proxy detection fails closed except for local DNS SOCKS', function () {
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => null], function () {
        $url = 'https://8.8.8.8/';
        assert_same(false, wallos_proxy_uses_remote_dns($url), 'direct request');
        foreach (['http://proxy:3128', 'https://proxy:443', 'socks5h://proxy:1080',
            'socks4a://proxy:1080', 'proxy:3128', 'HTTP://proxy:3128', 'unknown://proxy:1080'] as $proxy) {
            putenv('all_proxy=' . $proxy);
            assert_same(true, wallos_proxy_uses_remote_dns($url), $proxy);
        }
        foreach (['socks4://proxy:1080', 'socks5://proxy:1080', 'SOCKS5://proxy:1080'] as $proxy) {
            putenv('all_proxy=' . $proxy);
            assert_same(false, wallos_proxy_uses_remote_dns($url), $proxy);
        }
        putenv('https_proxy=socks5://proxy:1080');
        putenv('all_proxy=http://proxy:3128');
        assert_same(false, wallos_proxy_uses_remote_dns($url), 'selected proxy takes precedence');
    });
});

wallos_test('remote DNS proxies block arbitrary logos and webhook URLs before transport', function () {
    require_once WALLOS_ROOT . '/includes/logo_fetch.php';
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => null], function () {
        foreach (['http://proxy:3128', 'https://proxy:443', 'socks5h://proxy:1080',
            'socks4a://proxy:1080', 'proxy:3128'] as $proxy) {
            putenv('all_proxy=' . $proxy);
            $result = wallos_fetch_logo_url('https://8.8.8.8/logo.png');
            assert_same(false, $result['success'], $proxy);
            assert_same('invalid_ip', $result['error'], 'unverifiable destination rejected');
            $script = 'require ' . var_export(WALLOS_ROOT . '/includes/ssrf_helper.php', true)
                . '; validate_webhook_url_for_ssrf("https://8.8.8.8/webhook", null, [], 1); echo "UNSAFE";';
            $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));
            $response = json_decode($output ?? '', true);
            assert_same(false, $response['success'] ?? null, 'JSON security block');
            assert_same(true, strpos($response['message'] ?? '', 'Security Block:') === 0, 'security error');
            assert_same(true, wallos_catalogue_proxy_dns('https://cdn.jsdelivr.net/a.png'), 'catalogue exemption retained');
            assert_same(true, wallos_discord_via_proxy('https://discord.com/api/webhooks/1/x'), 'Discord exemption retained');
        }
        require_once WALLOS_ROOT . '/includes/ssrf_helper.php';
        foreach ([null, 'socks4://proxy:1080', 'socks5://proxy:1080'] as $proxy) {
            putenv($proxy === null ? 'all_proxy' : 'all_proxy=' . $proxy);
            $result = validate_webhook_url_for_ssrf('https://8.8.8.8/webhook', null, [], 1);
            assert_same('8.8.8.8', $result['ip'], 'direct/local DNS validation retained');
            assert_same(443, $result['port'], 'pin port retained');
        }
    });
});

wallos_test('saved notification and OIDC URLs are revalidated when the proxy changes', function () {
    require_once WALLOS_ROOT . '/includes/ssrf_helper.php';
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => null,
        'no_proxy' => '*', 'SSRF_ALLOWLIST' => '127.0.0.1'], function () {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE admin (local_webhook_notifications_allowlist TEXT, allow_standard_users_local_webhooks INTEGER)');
        $db->exec("INSERT INTO admin VALUES ('', 1)");
        // Persist before the deployment enables a proxy, as notification settings do.
        $db->exec('CREATE TABLE saved_urls (url TEXT)');
        $db->exec("INSERT INTO saved_urls VALUES ('https://8.8.8.8/hook'), ('http://127.0.0.1:8080/hook')");
        try {
            $rows = $db->query('SELECT url FROM saved_urls');
            $urls = [];
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) $urls[] = $row['url'];
            foreach ([null, 'socks4://proxy:1080', 'socks5://proxy:1080'] as $proxy) {
                putenv($proxy === null ? 'all_proxy' : 'all_proxy=' . $proxy);
                foreach ($urls as $url) {
                    assert_true(is_array(is_url_safe_for_ssrf($url, $db, 1)), 'saved URL works with local resolution');
                    assert_true(is_array(validate_oidc_endpoint_url($url, $db)), 'OIDC preserves local resolution and admin allowlist');
                }
            }
            foreach (['http://proxy:3128', 'https://proxy:443', 'socks5h://proxy:1080',
                'socks4a://proxy:1080', 'proxy:3128', 'unknown://proxy:1080'] as $proxy) {
                putenv('all_proxy=' . $proxy);
                foreach ($urls as $url) {
                    assert_same(false, is_url_safe_for_ssrf($url, $db, 1), 'saved notification rejected: ' . $proxy);
                    assert_same(false, validate_oidc_endpoint_url($url, $db), 'OIDC rejected: ' . $proxy);
                }
                assert_same(false, validate_oidc_endpoint_url('https://discord.com/token', $db), 'OIDC does not inherit Discord exemption');
            }
            putenv('https_proxy=socks5://proxy:1080');
            assert_true(is_array(is_url_safe_for_ssrf($urls[0], $db, 1)), 'HTTPS selection overrides remote all_proxy');
            assert_true(is_array(validate_oidc_endpoint_url($urls[0], $db)), 'OIDC uses selected HTTPS proxy');
            assert_same(false, is_url_safe_for_ssrf($urls[1], $db, 1), 'HTTP still selects remote all_proxy');
            putenv('http_proxy=socks4://proxy:1080');
            assert_true(is_array(is_url_safe_for_ssrf($urls[1], $db, 1)), 'HTTP scheme proxy override');
            putenv('https_proxy=http://proxy:3128');
            assert_same(false, is_url_safe_for_ssrf($urls[0], $db, 1), 'remote HTTPS wins over local HTTP');
            assert_same(false, validate_oidc_endpoint_url($urls[0], $db), 'OIDC remote HTTPS wins');
        } finally { $db->close(); }
    });
});

wallos_test('Discord proxy exemption requires HTTPS and the standard TLS port', function () {
    require_once WALLOS_ROOT . '/includes/ssrf_helper.php';
    http_proxy_with_env(['http_proxy' => null, 'https_proxy' => null, 'all_proxy' => 'socks5h://proxy:1080'], function () {
        foreach (['https://discord.com:443/api/webhooks/1/x', 'https://ptb.discordapp.com/api/webhooks/1/x'] as $url) {
            assert_same(true, wallos_discord_via_proxy($url), 'trusted Discord TLS endpoint');
            assert_true(is_array(is_url_safe_for_ssrf($url, null, 1)), 'cron retains trusted Discord delivery');
            assert_true(is_array(validate_webhook_url_for_ssrf($url, null, [], 1)), 'interactive retains trusted Discord delivery');
        }
        foreach (['http://discord.com/api/webhooks/1/x', 'https://discord.com:8443/x',
            'http://discordapp.com:443/x', 'https://discord.com.attacker.test/x',
            'https://discord.com@attacker.test/x'] as $url) {
            assert_same(false, wallos_discord_via_proxy($url), 'untrusted endpoint: ' . $url);
            assert_same(false, is_url_safe_for_ssrf($url, null, 1), 'cron fails closed: ' . $url);
            $script = 'require ' . var_export(WALLOS_ROOT . '/includes/ssrf_helper.php', true)
                . '; validate_webhook_url_for_ssrf(' . var_export($url, true) . ', null, [], 1); echo "UNSAFE";';
            $response = json_decode(shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)) ?? '', true);
            assert_same(false, $response['success'] ?? null, 'interactive fails closed');
        }
    });
});
