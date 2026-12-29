<?php
require_once WALLOS_ROOT . '/includes/wxpusher.php';

wallos_test('WxPusher settings stay with their owner, including on a blank token edit', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 1, 'alice');
    wallos_test_create_user($db, 2, 'bob');
    require WALLOS_ROOT . '/migrations/000079.php';

    assert_same(false, wxpusher_settings($db, 1), 'off by default');
    assert_same(null, wxpusher_token($db, 1, ''), 'no saved SPT');
    assert_same(null, wxpusher_token($db, 1, 'AT_example'), 'application tokens are not personal tokens');
    assert_same(null, wxpusher_token($db, 1, 'SPT_a;SPT_b'), 'only one recipient');
    assert_same(null, wxpusher_token($db, 1, ['SPT_a']), 'no arrays');
    assert_same('SPT_a', wxpusher_token($db, 1, ' SPT_a '), 'trim pasted whitespace');
    assert_true(wxpusher_save($db, 1, 1, 'SPT_a'), 'save');
    assert_same(null, wxpusher_token($db, 2, ''), 'no cross-account fallback');
    assert_true(wxpusher_save($db, 2, 1, 'SPT_b'), 'second user');
    assert_true(wxpusher_save($db, 1, 0, wxpusher_token($db, 1, '')), 'disable and retain');
    assert_same(['enabled' => 0, 'spt' => 'SPT_a'], wxpusher_settings($db, 1), 'disabled');
    assert_true(wxpusher_save($db, 1, 1, 'SPT_rotated'), 'replace');
    assert_same('SPT_rotated', wxpusher_token($db, 1, ''), 'new token');
    assert_same('SPT_b', wxpusher_token($db, 2, ''), 'other token unchanged');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM wxpusher_notifications'), 'one row per user');
    $db->close();
});

wallos_test('WxPusher reminders use localized labels without household or financial details', function () {
    require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
    $labels = ['wallos_notification' => 'Wallos', 'upcoming_payments' => 'Renewals', 'payment_period' => 'Period'];
    $entry = ['name' => 'private', 'formatted_price' => '$20', 'payer' => 'alice'];
    $batch = [1 => [$entry], 2 => [$entry]];
    assert_same("Wallos\nRenewals", wxpusher_reminder($batch, false, $labels), 'multiple payers');
    assert_same("Wallos\nPeriod", wxpusher_reminder([1 => []], true, $labels), 'period start only');
    assert_same("Wallos\nRenewals\nPeriod", wxpusher_reminder($batch, true, $labels), 'both events');
});

wallos_test('WxPusher requires HTTP, API and single-recipient acceptance', function () {
    $ok = '{"code":1000,"success":true,"data":[{"code":1000}]}';
    assert_true(wxpusher_accepted(200, $ok), 'accepted');
    assert_same(false, wxpusher_accepted(302, $ok), 'redirect');
    assert_same(false, wxpusher_accepted(500, $ok), 'HTTP error');
    foreach ([
        false, 'not JSON', '{}', '{"code":1000,"data":[]}',
        '{"code":1001,"data":[{"code":1000}]}',
        '{"code":1000,"success":false,"data":[{"code":1000}]}',
        '{"code":1000,"data":[{"code":1001}]}',
        '{"code":1000,"data":[{"code":1000,"success":false}]}',
        '{"code":1000,"data":[{"code":1000},{"code":1000}]}',
        '{"code":1000,"data":{"0":{"code":1000}}}',
        '{"code":1000,"data":[null]}'
    ] as $body) {
        assert_same(false, wxpusher_accepted(200, $body), 'unconfirmed response');
    }
});
