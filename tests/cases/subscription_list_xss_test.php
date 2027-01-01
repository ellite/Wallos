<?php
/* The escaping helpers live in a dependency-free include. */
function list_xss_load_helpers() {
    if (function_exists('htmlSafe')) {
        return;
    }
    require_once WALLOS_ROOT . '/includes/html_text.php';
}

wallos_test('stored names are escaped exactly once, whether or not they were stored escaped', function () {
    list_xss_load_helpers();
    assert_same('Cloud &amp; Co', htmlSafe('Cloud & Co'), 'raw ampersand escaped');
    assert_same('Cloud &amp; Co', htmlSafe('Cloud &amp; Co'), 'already-escaped value not escaped twice');
    assert_same('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', htmlSafe('<img src=x onerror="alert(1)">'), 'raw tag neutralised');
    assert_same('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', htmlSafe('&lt;img src=x onerror=&quot;alert(1)&quot;&gt;'), 'escaped tag stays inert text');
    assert_same('&quot;&gt;&lt;svg onload=x&gt;', htmlSafe('"><svg onload=x>'), 'attribute breakout neutralised');
    assert_same('', htmlSafe(null), 'null is empty');
});

wallos_test('the subscription list page escapes every stored name it prints', function () {
    $patterns = [
        'includes/list_subscriptions.php' => ["htmlSafe(\$heading)", "htmlSafe(\$subscription['name'])", "htmlSafe(translate('payment_method'"],
        'subscriptions.php' => ["htmlSafe(\$category['name'])", "htmlSafe(\$payment['name'])", "htmlSafe(\$member['name'])"],
        'includes/filters_menu.php' => ["htmlSafe(\$member['name'])", "htmlSafe(\$category['name'])", "htmlSafe(\$payment['name'])"],
    ];
    foreach ($patterns as $file => $needles) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        foreach ($needles as $needle) {
            assert_true(strpos($source, $needle) !== false, $file . ' escapes ' . $needle);
        }
        assert_true(!preg_match('/<\?= \$(subscription|member|category|payment)\[\'name\'\] \?>/', $source), $file . ' has no unescaped name echo');
    }
});

wallos_test('the statistics page and chart legend escape stored names', function () {
    $stats = file_get_contents(WALLOS_ROOT . '/stats.php');
    foreach (["htmlSafe(\$member['name'])", "htmlSafe(\$categoryName)", "htmlSafe(\$payment['name'])",
              "htmlSafe(\$mostExpensiveSubscription['name'])", "htmlSafe(\$cheapestSubscription['name'])", "htmlSafe(\$oldestSubscription['name'])"] as $needle) {
        assert_true(strpos($stats, $needle) !== false, 'stats.php escapes ' . $needle);
    }
    assert_true(!preg_match('/<\?= \$\w*Subscription\[\'name\'\] \?>/', $stats), 'stats.php has no unescaped subscription name echo');
    assert_true(!preg_match('/alt="\' \. \$\w+\[\'name\'\]/', $stats), 'stats.php has no unescaped name in alt/title attributes');
    $js = file_get_contents(WALLOS_ROOT . '/scripts/stats.js');
    assert_true(!preg_match('/innerHTML\s*=.*p\.label/', $js), 'the chart legend never writes labels with innerHTML');
    assert_contains('title: { formatter: label => `${escapeHtml(label)}', $js, 'the chart tooltip, which is HTML, escapes the label');
});

wallos_test('the calendar and the replacement list do not escape a stored name twice', function () {
    foreach (['calendar.php' => "\$payment['name']", 'subscriptions.php' => "\$sub['name']"] as $file => $name) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_contains('htmlSafe(' . $name . ')', $source, $file . ' escapes the name once');
        assert_not_contains('htmlspecialchars(' . $name . ')', $source, $file . ' does not escape it again');
    }
});

wallos_test('the details popup gets stored names as plain text', function () {
    $databasePath = wallos_test_database();
    $db = new SQLite3($databasePath);
    $db->busyTimeout(5000);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (901, 'Food &amp; Fun', 1)");
    $db->exec("INSERT INTO household (id, name, user_id) VALUES (901, 'Tom &amp; Ann', 1)");
    $db->exec("INSERT INTO folders (id, name, color, user_id) VALUES (901, 'Home &amp; Work', '#ffffff', 1)");
    $db->exec("INSERT INTO payment_methods (id, name, icon, enabled, user_id) VALUES (901, 'Card &amp; Cash', 'card.png', 1, 1)");
    $db->close();

    // The popup needs what every page has set up before including it.
    $runner = WALLOS_TEST_TMP . '/popup-runner.php';
    file_put_contents($runner, <<<'RUNNER'
<?php
$db = new SQLite3($argv[1]);
$db->busyTimeout(5000);
$userId = 1;
$version = 'test';
$i18n = [];
$subscriptions = [['id' => 901, 'name' => 'Ben &amp; Jerry&#039;s Club']];
function translate($text, $translations) { return $text; }

require $argv[2] . '/includes/subscription_details_popup.php';
RUNNER);

    $html = shell_exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($runner)
        . ' ' . escapeshellarg($databasePath) . ' ' . escapeshellarg(WALLOS_ROOT) . ' 2>/dev/null');
    preg_match('/window\.subscriptionLookups = (.*);/', (string) $html, $match);
    $lookups = json_decode($match[1] ?? '', true);

    assert_same("Ben & Jerry's Club", $lookups['subscriptionNames'][901] ?? null, 'subscription name');
    assert_same('Food & Fun', $lookups['categories'][901] ?? null, 'category name');
    assert_same('Tom & Ann', $lookups['members'][901] ?? null, 'household member name');
    assert_same('Home & Work', $lookups['folders'][901]['name'] ?? null, 'folder name');
    assert_same('Card & Cash', $lookups['paymentMethods'][901]['name'] ?? null, 'payment method name');
});

wallos_test('settings, profile, admin and dashboard escape stored names once', function () {
    $fields = [
        'settings.php' => ["\$member['name']", "\$category['name']", "\$currency['symbol']", "\$currency['name']", "\$currency['code']", "\$payment['name']"],
        'profile.php' => ["\$userData['username']", "\$userData['firstname']", "\$userData['lastname']", "\$userData['email']", "\$currency['name']"],
        'admin.php' => ["\$user['username']", "\$user['email']"],
        'index.php' => ["\$first_name"],
    ];
    foreach ($fields as $file => $names) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        foreach ($names as $name) {
            assert_contains('htmlSafe(' . $name . ')', $source, $file . ' escapes ' . $name . ' once');
            assert_not_contains('htmlspecialchars(' . $name . ')', $source, $file . ' does not escape ' . $name . ' again');
        }
    }
});
