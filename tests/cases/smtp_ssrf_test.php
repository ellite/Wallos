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

wallos_test('the SMTP check returns the address it validated, so the sender can pin it', function () {
    $db = wallos_test_smtp_allowlist(0);
    assert_same('8.8.8.8', validate_smtp_host('8.8.8.8', 587, $db, 2), 'an address is returned as it is');
    assert_same('[2001:4860:4860::8888]', validate_smtp_host('2001:4860:4860::8888', 587, $db, 2), 'IPv6 is bracketed for PHPMailer');
    assert_same(false, validate_smtp_host('::1', 25, $db, 1), 'IPv6 loopback is refused');
    assert_same('127.0.0.1', validate_smtp_host('localhost', 25, wallos_test_smtp_local(), 1), 'a name comes back as its address');

    foreach (['endpoints/notifications/testemailnotifications.php', 'endpoints/cronjobs/sendnotifications.php',
        'endpoints/cronjobs/sendcancellationnotifications.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_contains('$mail->Host = $smtpHost;', $source, $path . ' connects to the validated address');
        assert_contains("'peer_name'", $source, $path . ' still verifies the certificate against the name');
    }
});

function wallos_test_smtp_local()
{
    $db = wallos_test_smtp_allowlist(0);
    $db->exec("UPDATE admin SET local_webhook_notifications_allowlist = 'localhost'");
    return $db;
}
