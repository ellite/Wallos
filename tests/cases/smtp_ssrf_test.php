<?php
require_once WALLOS_ROOT . '/includes/ssrf_helper.php';

function wallos_test_smtp_allowlist($allowStandardUsers)
{
    $db = new SQLite3(':memory:');
    $db->exec('CREATE TABLE admin (local_webhook_notifications_allowlist TEXT, allow_standard_users_local_webhooks INTEGER)');
    $db->exec("INSERT INTO admin VALUES ('10.0.0.25', " . (int) $allowStandardUsers . ')');
    return $db;
}

wallos_test('an allowlisted internal SMTP host is for the administrator unless standard users are allowed', function () {
    $db = wallos_test_smtp_allowlist(0);
    assert_true((bool) validate_smtp_host('10.0.0.25', 25, $db, 1), 'the administrator may use it');
    assert_true(!validate_smtp_host('10.0.0.25', 25, $db, 2), 'a standard user may not');
    assert_true(!validate_smtp_host('10.0.0.25', 25, $db), 'an unknown caller may not');
    assert_true((bool) validate_smtp_host('8.8.8.8', 25, $db, 2), 'public servers stay open to everyone');

    $db = wallos_test_smtp_allowlist(1);
    assert_true((bool) validate_smtp_host('10.0.0.25', 25, $db, 2), 'a standard user may once the setting allows it');
    assert_true(!validate_smtp_host('10.0.0.26', 25, $db, 2), 'still only what is allowlisted');
});
