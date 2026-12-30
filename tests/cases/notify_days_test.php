<?php
require_once WALLOS_ROOT . '/includes/notify_days.php';

wallos_test('notification days validate and normalize without coercion', function () {
    assert_same([-1, null], notificationDaysInput([]), 'default');
    assert_same([0, null], notificationDaysInput(['notify_days_list' => '[0]']), 'due today');
    assert_same([1, '[1,7,180]'], notificationDaysInput(['notify_days_list' => '[180,1,7]']), 'multiple');
    assert_same([7, null], notificationDaysInput(['notify_days_before' => '7'], ['notify_days_before' => 1, 'notify_days_list' => '[1,7]']), 'explicit scalar clears list');
    assert_same([1, '[1,7]'], notificationDaysInput(['name' => 'new'], ['notify_days_before' => 1, 'notify_days_list' => '[1,7]']), 'unrelated edit');
    foreach (['[]', '[true,7]', '[1.0,7]', '["1",7]', '[-1,7]', '[181]', '[1,1]', '{"0":1}', 'null'] as $bad) {
        $rejected = false;
        try { notificationDaysInput(['notify_days_list' => $bad]); } catch (InvalidArgumentException $e) { $rejected = true; }
        assert_true($rejected, 'reject ' . $bad);
    }
    foreach (['7x', '1.0', true, [], 181, -2] as $bad) {
        $rejected = false;
        try { notificationDaysInput(['notify_days_before' => $bad]); } catch (InvalidArgumentException $e) { $rejected = true; }
        assert_true($rejected, 'reject scalar');
    }
});

wallos_test('notification matching uses calendar days and never sends after due date', function () {
    $row = ['notify_days_before' => '[0,1,7]'];
    foreach (['00:00:00', '12:35:00', '23:59:59'] as $time) {
        assert_same(1, notificationDaysUntil(new DateTime('2026-12-30 ' . $time), '2026-12-31'), 'tomorrow');
        assert_same(0, notificationDaysUntil(new DateTime('2026-12-30 ' . $time), '2026-12-30'), 'today');
    }
    assert_same([0,1,7], notificationDaysEffective($row, 3), 'multi overrides global');
    assert_same([3], notificationDaysEffective(['notify_days_before' => -1], 3), 'global default');
    assert_same(-1, notificationDaysUntil(new DateTime('2026-12-30'), '2026-12-29'), 'past remains negative');
});

wallos_test('notification JSON migration is transactional and repeatable from both schemas', function () {
    foreach ([false, true] as $dual) {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY, notify_days_before INTEGER, keep TEXT)');
        $db->exec("INSERT INTO subscriptions VALUES (1,-1,'a'),(2,0,'b'),(3,365,'c'),(4,NULL,'d')");
        if ($dual) {
            $db->exec('ALTER TABLE subscriptions ADD COLUMN notify_days_list TEXT');
            $db->exec("UPDATE subscriptions SET notify_days_list='[7,0,3]' WHERE id=1");
        }
        $db->exec('CREATE TABLE migrations (migration TEXT)');
        if ($dual) $db->exec("INSERT INTO migrations VALUES ('migrations/000079_notify_days.php')");
        $db->exec('BEGIN IMMEDIATE');
        require WALLOS_ROOT . '/migrations/000080_notify_days_json.php';
        require WALLOS_ROOT . '/migrations/000080_notify_days_json.php';
        $db->exec('COMMIT');
        assert_same($dual ? 1 : 0, $db->querySingle('SELECT COUNT(*) FROM migrations'), 'old migration marker untouched');
        assert_same($dual ? '[0,3,7]' : '[-1]', $db->querySingle('SELECT notify_days_before FROM subscriptions WHERE id=1'), 'normalized');
        assert_same('[365]', $db->querySingle('SELECT notify_days_before FROM subscriptions WHERE id=3'), 'legacy range retained');
        assert_same('[-1]', $db->querySingle('SELECT notify_days_before FROM subscriptions WHERE id=4'), 'null follows current global fallback');
        assert_same(0, $db->querySingle("SELECT COUNT(*) FROM pragma_table_info('subscriptions') WHERE name='notify_days_list'"), 'no physical list');
        $column = $db->querySingle("SELECT * FROM pragma_table_info('subscriptions') WHERE name='notify_days_before'", true);
        assert_same('TEXT', $column['type'], 'text affinity');
        assert_same(1, $column['notnull'], 'not null');
        assert_same("'[-1]'", $column['dflt_value'], 'JSON default');
        assert_same('abcd', $db->querySingle("SELECT group_concat(keep, '') FROM subscriptions"), 'unrelated values retained');
    }
});

wallos_test('invalid migration data leaves schema and rows intact', function () {
    foreach (["'oops'", "'[1,true]'", "'[1,1]'", "'[7,777]'", "'-2'"] as $bad) {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE subscriptions (notify_days_before INTEGER)');
        $db->exec("INSERT INTO subscriptions VALUES (7), ($bad)");
        $before = $db->querySingle("SELECT sql FROM sqlite_master WHERE name='subscriptions'");
        $failed = false;
        try { require WALLOS_ROOT . '/migrations/000080_notify_days_json.php'; } catch (Throwable $e) { $failed = true; }
        assert_true($failed, 'invalid data refused');
        assert_same($before, $db->querySingle("SELECT sql FROM sqlite_master WHERE name='subscriptions'"), 'schema rolled back');
        assert_same(7, $db->querySingle('SELECT notify_days_before FROM subscriptions LIMIT 1'), 'earlier row untouched');
    }
});

wallos_test('canonical storage projects compatible public fields', function () {
    assert_same('[0,3,7]', notificationDaysStorage(['notify_days_list' => [7,0,3]]), 'canonical JSON');
    assert_same('[7]', notificationDaysStorage(['notify_days_before' => 7], ['notify_days_before' => '[0,7]']), 'scalar reset');
    assert_same('[0,7]', notificationDaysStorage([], ['notify_days_before' => '[0,7]']), 'omission');
    assert_same('[0,7]', notificationDaysStorage(['notify_days_before' => 'bad', 'notify_days_list' => [7,0]]), 'array wins');
    assert_same(['notify_days_before' => 0, 'notify_days_list' => [0,3,7]], notificationDaysPublic(['notify_days_before' => '[0,3,7]']), 'public projection');
    assert_same(['notify_days_before' => 365, 'notify_days_list' => null], notificationDaysPublic(['notify_days_before' => '[365]']), 'legacy single');
});

function notify_days_api($file, $endpoint, $post)
{
    $script = <<<'CODE'
chdir($argv[1] . '/api/subscriptions');
$db = new SQLite3($argv[2]);
$_POST = $_REQUEST = json_decode($argv[3], true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$source = file_get_contents($argv[4]);
$source = str_replace("require_once '../../includes/connect_endpoint.php';", '', $source);
eval('?>' . $source);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file)
        . ' ' . escapeshellarg(json_encode($post)) . ' ' . escapeshellarg($endpoint));
    return json_decode((string) $output, true);
}

wallos_test('notification API create edit list clone and bulk reset retain canonical days', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("UPDATE user SET api_key='notification-test' WHERE id=1");
    $auth = ['api_key' => 'notification-test'];
    $response = notify_days_api($file, 'set_subscriptions.php', $auth + [
        'action' => 'add', 'name' => 'Days', 'price' => '10',
        'currency_id' => $db->querySingle('SELECT id FROM currencies WHERE user_id=1 LIMIT 1'),
        'cycle' => '3', 'frequency' => '1', 'next_payment' => '2027-02-01',
        'notify_days_list' => '[180,0,7]',
    ]);
    assert_same(true, $response['success'] ?? null, 'created');
    $id = (int) ($response['subscriptionId'] ?? 0);
    $edit = $auth + ['action' => 'edit', 'id' => $id];
    assert_same('[0,7,180]', $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE id=$id"), 'JSON stored');
    assert_same(true, notify_days_api($file, 'set_subscriptions.php', $edit + ['price' => '11'])['success'] ?? null, 'unrelated edit');
    assert_same('[0,7,180]', $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE id=$id"), 'selection preserved');
    foreach (['[true,7]', '[1.5,7]', '["7",0]', '[-1,0]', '[181]'] as $bad) {
        assert_same(false, notify_days_api($file, 'set_subscriptions.php', $edit + ['notify_days_list' => $bad])['success'] ?? null, 'invalid list refused');
    }
    $list = notify_days_api($file, 'get_subscriptions.php', $auth);
    assert_same([0,7,180], $list['subscriptions'][0]['notify_days_list'] ?? null, 'array exposed');
    $copy = (int) (notify_days_api($file, 'clone.php', $auth + ['id' => $id])['subscriptionId'] ?? 0);
    assert_true($copy > 0, 'clone created');
    assert_same('[0,7,180]', $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE id=$copy"), 'clone retains list');
    assert_same(true, notify_days_api($file, 'set_subscriptions.php', $edit + ['notify_days_before' => '0'])['success'] ?? null, 'explicit scalar');
    assert_same('[0]', $db->querySingle("SELECT notify_days_before FROM subscriptions WHERE id=$id"), 'scalar clears list');
    $single = notify_days_api($file, 'get_subscription.php', $auth + ['id' => $id]);
    assert_same(0, $single['subscription']['notify_days_before'] ?? null, 'due day exposed as integer');
    assert_same(null, $single['subscription']['notify_days_list'] ?? null, 'single exposes null list');
    assert_same(false, notify_days_api($file, 'bulk_edit.php', $auth + ['ids' => "$id,$copy", 'action' => 'set_notify_days', 'value' => '7x'])['success'] ?? null, 'bulk rejects coercion');
    $bulk = notify_days_api($file, 'bulk_edit.php', $auth + ['ids' => "$id,$copy", 'action' => 'set_notify_days', 'value' => '-1']);
    assert_same(true, $bulk['success'] ?? null, 'bulk reset');
    assert_same(2, $db->querySingle("SELECT COUNT(*) FROM subscriptions WHERE notify_days_before='[-1]'"), 'both default');
});

wallos_test('both calendar exporters preserve their existing reminder fallback behavior', function () {
    foreach (['endpoints/subscription/exportcalendar.php', 'api/subscriptions/get_ical_feed.php'] as $file) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $file);
        preg_match('/\$subscription = notificationDaysPublic\(\$subscription\);\s*\$subscription\[.trigger.\] = [^;]+;/', $source, $matches);
        assert_true(!empty($matches), 'calendar decodes JSON before its existing trigger rule');
        if (!$matches) continue;
        foreach (['[-1]' => ($file === 'api/subscriptions/get_ical_feed.php' ? 5 : -1), '[0]' => 1, '[7]' => 7, '[0,3,7]' => 1] as $stored => $expected) {
            $subscription = ['notify_days_before' => $stored];
            $globalNotificationDays = 5;
            eval($matches[0]);
            assert_same($expected, $subscription['trigger'], "$file $stored");
        }
    }
});

wallos_test('JSON migration preserves indexes and triggers on both SQLite strategies', function () {
    foreach ([false, true] as $fallback) {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY, notify_days_before INTEGER DEFAULT -1, name TEXT)');
        $db->exec("INSERT INTO subscriptions VALUES (1,7,'keep')");
        $db->exec('CREATE INDEX notification_index ON subscriptions(notify_days_before)');
        $db->exec('CREATE TABLE audit (day TEXT)');
        $db->exec('CREATE TRIGGER notification_audit AFTER UPDATE OF notify_days_before ON subscriptions BEGIN INSERT INTO audit VALUES (new.notify_days_before); END');
        $source = file_get_contents(WALLOS_ROOT . '/migrations/000080_notify_days_json.php');
        if ($fallback) {
            $source = str_replace("version_compare(SQLite3::version()['versionString'], '3.35.0', '>=')", 'false', $source);
        }
        eval('?>' . $source);
        assert_same('[7]', $db->querySingle('SELECT notify_days_before FROM subscriptions'), 'JSON value');
        assert_same(2, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('notification_index','notification_audit')"), 'schema objects preserved');
        $db->exec("UPDATE subscriptions SET notify_days_before='[3]' WHERE id=1");
        assert_same('[3]', $db->querySingle('SELECT day FROM audit ORDER BY rowid DESC LIMIT 1'), 'trigger uses canonical column');
        $before = $db->querySingle('SELECT COUNT(*) FROM audit');
        eval('?>' . $source);
        assert_same($before, $db->querySingle('SELECT COUNT(*) FROM audit'), 'rerun does not fire update triggers');
    }
});
