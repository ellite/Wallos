<?php
/*
  Regression guards for three privately reported issues:

  - GHSA-cxr3: editing a subscription through endpoints/subscription/add.php
    rewrote another user's payer and category links, because the edited id was
    never checked against the signed-in user.
  - GHSA-9gpf: an OIDC preferred_username was stored raw and echoed unescaped
    on the admin cron pages.
  - GHSA-55q2: the iCalendar export URL carried the account's API key, which
    also opens every write endpoint.
*/

wallos_test('editing a subscription checks it belongs to the user before touching its links (GHSA-cxr3)', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/subscription/add.php');
    $check = strpos($source, 'The specified subscription does not exist or does not belong to you.');
    $save = strpos($source, 'saveSubscriptionPayers(');
    assert_true($check !== false, 'add.php refuses a foreign subscription id');
    assert_true($check !== false && $save !== false && $check < $save, 'the check runs before the payer and category links are rewritten');
    assert_contains("SELECT id FROM subscriptions WHERE id = :id AND user_id = :userId\");\r\n    \$editStmt->bindValue(':id', (int) \$_POST['id']", $source,
        'the check is on the edited id itself');
});

wallos_test('OIDC usernames and names are escaped at storage, and cron pages escape them on output (GHSA-9gpf)', function () {
    $callback = file_get_contents(WALLOS_ROOT . '/includes/oidc/handle_oidc_callback.php');
    assert_contains("htmlspecialchars(trim((string) (\$userInfo['preferred_username']", $callback, 'preferred_username is escaped before it is stored');

    $create = file_get_contents(WALLOS_ROOT . '/includes/oidc/oidc_create_user.php');
    assert_contains('$firstname = htmlspecialchars(', $create, 'first name is escaped');
    assert_contains('$lastname = htmlspecialchars(', $create, 'last name is escaped');

    foreach (['endpoints/cronjobs/sendnotifications.php', 'endpoints/cronjobs/sendcancellationnotifications.php', 'endpoints/cronjobs/updateexchange.php'] as $path) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);
        assert_true(preg_match('/echo "For user: " \. \$\w+\[\'username\'\]/', $source) !== 1, $path . ' does not echo a raw username');
        assert_true(preg_match('/echo "No email set for " \. \(\$user/', $source) !== 1, $path . ' does not echo a raw household name');
    }

    // Already-escaped names are not escaped a second time.
    assert_same('a&amp;b &lt;img&gt;', htmlspecialchars('a&amp;b <img>', ENT_QUOTES, 'UTF-8', false), 'existing entities survive output escaping');
});

wallos_test('the iCalendar export uses a calendar-only token instead of the API key (GHSA-55q2)', function () {
    $db = wallos_test_open_database();
    $columns = [];
    $result = $db->query('PRAGMA table_info(user)');
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $columns[] = $row['name'];
    }
    assert_true(in_array('ical_token', $columns, true), 'the user table has an ical_token column');

    wallos_test_create_user($db, 2, 'alice');
    wallos_test_create_user($db, 3, 'bob');
    $db->exec("UPDATE user SET ical_token = 'same' WHERE id = 2");
    $duplicate = @$db->exec("UPDATE user SET ical_token = 'same' WHERE id = 3");
    assert_same(false, $duplicate, 'calendar tokens are unique');
    $db->close();

    $page = file_get_contents(WALLOS_ROOT . '/calendar.php');
    assert_not_contains("\$userData['api_key']", $page, 'the calendar page no longer renders the API key');
    assert_contains('id="icalToken"', $page, 'the calendar page renders the calendar token');

    $script = file_get_contents(WALLOS_ROOT . '/scripts/calendar.js');
    assert_contains('?token=', $script, 'the export URL uses the calendar token');
    assert_not_contains('api_key=', $script, 'the export URL no longer carries the API key');

    $feed = file_get_contents(WALLOS_ROOT . '/api/subscriptions/get_ical_feed.php');
    assert_contains('WHERE ical_token = :token', $feed, 'the feed accepts the calendar token');
});

wallos_test('the web form cannot make a subscription its own replacement', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/subscription/add.php');
    assert_true(strpos($source, "(int) \$replacementSubscriptionId === (int) \$_POST['id']") !== false,
        'add.php drops a self reference');
});

wallos_test('adding a user compares the username as text when looking for a duplicate', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/admin/adduser.php');
    assert_not_contains("':username', \$username, SQLITE3_INTEGER", $source, 'a name bound as a number matches nobody');
});
