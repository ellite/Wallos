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
