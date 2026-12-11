<?php
require_once WALLOS_ROOT . '/includes/payment_schedule.php';
require_once WALLOS_ROOT . '/includes/budget_period_calculations.php';
require_once __DIR__ . '/api_folders_actions_test.php';

wallos_test('a month-end subscription returns to its billing day after a short month', function () {
    $date = '2027-01-31';
    $seen = [];
    for ($i = 0; $i < 4; $i++) {
        $date = wallos_advance_payment($date, 1, 3, new DateTime($date), true, '2027-01-31')->format('Y-m-d');
        $seen[] = $date;
    }
    assert_same(['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'], $seen, 'monthly keeps the 31st');
    assert_same('2027-03-31', wallos_advance_payment('2027-01-31', 1, 3, new DateTime('2027-03-10'))->format('Y-m-d'), 'catching up several months');
    assert_same('2028-02-29', wallos_advance_payment('2027-02-28', 1, 4, new DateTime('2027-03-01'), false, '2024-02-29')->format('Y-m-d'), 'leap day returns');
    assert_same('2027-03-15', wallos_advance_payment('2027-02-15', 1, 3, new DateTime('2027-03-01'), false, '2027-01-31')->format('Y-m-d'), 'stale anchor ignored');
});

wallos_test('the anchor comes from the start date only when the next payment stands in for it', function () {
    assert_same('2027-01-31', wallos_anchor_date('2027-01-31', '2027-02-28', 3, 1), 'clamped month end');
    assert_same('2027-02-27', wallos_anchor_date('2027-01-31', '2027-02-27', 3, 1), 'not a month end');
    assert_same('2027-02-28', wallos_anchor_date('2027-01-31', '2027-02-28', 3, 2), 'off the two-month schedule');
    assert_same('2027-02-28', wallos_anchor_date(null, '2027-02-28', 3, 1), 'no start date');
    assert_same('2027-02-28', wallos_anchor_date('2027-01-31', '2027-02-28', 2, 1), 'weekly has no anchor day');
});

wallos_test('migration 000075 and the anchor rule agree on existing rows, and it can run twice', function () {
    $db = new SQLite3(':memory:');
    $db->exec('CREATE TABLE subscriptions (start_date TEXT, next_payment TEXT, cycle INTEGER, frequency INTEGER)');
    $rows = [
        ['2027-01-31', '2027-02-28', 3, 1], ['2027-01-31', '2027-02-27', 3, 1], ['2027-01-31', '2027-02-28', 3, 2],
        ['2026-11-30', '2027-02-28', 3, 3], ['2024-02-29', '2027-02-28', 4, 1], ['2027-01-31', '2027-04-30', 3, 1],
        ['', '2027-02-28', 3, 1], [null, '2027-03-03', 3, 1], ['2027-01-31', '2027-02-28', 2, 1],
    ];
    foreach ($rows as $row) {
        $stmt = $db->prepare('INSERT INTO subscriptions VALUES (?, ?, ?, ?)');
        foreach ($row as $index => $value) {
            $stmt->bindValue($index + 1, $value);
        }
        $stmt->execute();
    }
    include WALLOS_ROOT . '/migrations/000075.php';
    include WALLOS_ROOT . '/migrations/000075.php';

    $result = $db->query('SELECT anchor_date FROM subscriptions ORDER BY rowid');
    foreach ($rows as $row) {
        assert_same(wallos_anchor_date($row[0], $row[1], $row[2], $row[3]), $result->fetchArray(SQLITE3_NUM)[0], 'backfill: ' . implode(' ', $row));
    }
});

wallos_test('calendar occurrences use the anchor when the next payment is a clamped month end', function () {
    $occurrences = getSubscriptionOccurrencesInRange(
        ['next_payment' => '2027-02-28', 'anchor_date' => '2027-01-31', 'cycle' => 3, 'frequency' => 1, 'auto_renew' => 1],
        new DateTime('2027-03-01'),
        new DateTime('2027-04-30')
    );
    assert_same(['2027-03-31', '2027-04-30'], array_map(fn($d) => $d->format('Y-m-d'), $occurrences), 'projected on the billing day');
});

wallos_test('API saves the anchor and keeps it through unrelated edits, clone and renew', function () {
    [$file, $db] = wallos_api_fixture();
    $id = wallos_api_add_subscription($file, ['next_payment' => '2027-02-28', 'start_date' => '2027-01-31']);
    $anchor = fn($row) => $db->querySingle("SELECT anchor_date FROM subscriptions WHERE id=$row");
    assert_same('2027-01-31', $anchor($id), 'saved on add');

    $edit = ['api_key' => 'key-alice', 'action' => 'edit', 'id' => $id];
    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['price' => '11']);
    assert_same('2027-01-31', $anchor($id), 'kept when the date is unchanged');

    $copy = wallos_api_call($file, 'subscriptions/clone.php', ['api_key' => 'key-alice', 'id' => $id])['subscriptionId'] ?? 0;
    assert_same('2027-01-31', $anchor($copy), 'copied by clone');

    wallos_api_call($file, 'subscriptions/renew.php', ['api_key' => 'key-alice', 'id' => $id]);
    assert_same('2027-03-31', $db->querySingle("SELECT next_payment FROM subscriptions WHERE id=$id"), 'renewed onto the 31st');

    wallos_api_call($file, 'subscriptions/set_subscriptions.php', $edit + ['next_payment' => '2027-04-15']);
    assert_same('2027-04-15', $anchor($id), 'a new date replaces the anchor');
});
