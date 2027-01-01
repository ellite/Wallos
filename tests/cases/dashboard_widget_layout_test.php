<?php

require_once WALLOS_ROOT . '/includes/dashboard_widget_layout.php';

wallos_test('dashboard defaults keep upstream order and every widget visible when eligible', function () {
    $order = ['overdue', 'upcoming', 'ai', 'monthly_budget', 'period_budget', 'subscriptions', 'savings'];
    $default = array_fill_keys($order, true);

    assert_same($default, dashboard_widget_layout(null), 'an unset preference uses defaults');
    assert_same($default, dashboard_widget_layout('invalid JSON'), 'unreadable preferences use defaults');
    assert_same($default, dashboard_widget_layout('{"0":{"widget_id":"upcoming","enabled":false}}'),
        'a JSON object is not a list');
});

wallos_test('saved choices keep their order and visibility, with missing widgets appended', function () {
    $layout = dashboard_widget_layout('[
        {"widget_id":"savings","enabled":false},
        {"widget_id":"upcoming","enabled":true},
        {"widget_id":"retired","enabled":true},
        {"widget_id":"savings","enabled":true},
        {"widget_id":"ai","enabled":0}
    ]');

    assert_same([
        'savings' => false,
        'upcoming' => true,
        'overdue' => true,
        'ai' => true,
        'monthly_budget' => true,
        'period_budget' => true,
        'subscriptions' => true,
    ], $layout, 'unknown, duplicate and malformed choices do not override defaults or earlier choices');
});

wallos_test('a dashboard save accepts a complete list including an all-hidden layout', function () {
    $widgets = array_map(
        fn($id) => (object) ['widget_id' => $id, 'enabled' => false],
        array_reverse(array_keys(DASHBOARD_WIDGET_TITLES))
    );

    $layout = parse_dashboard_widget_layout($widgets);
    assert_same(array_fill_keys(array_reverse(array_keys(DASHBOARD_WIDGET_TITLES)), false),
        dashboard_widget_layout(json_encode($layout)), 'an all-hidden layout can be saved and read back');

    assert_same(null, parse_dashboard_widget_layout(array_slice($widgets, 1)), 'a missing widget is rejected');
    assert_same(null, parse_dashboard_widget_layout(array_merge($widgets, [$widgets[0]])), 'an extra widget is rejected');
    assert_same(null, parse_dashboard_widget_layout((object) $widgets), 'a JSON object is rejected');

    $widgets[0]->widget_id = 'unrecognised';
    assert_same(null, parse_dashboard_widget_layout($widgets), 'unknown IDs are rejected');
    $widgets[0]->widget_id = $widgets[1]->widget_id;
    assert_same(null, parse_dashboard_widget_layout($widgets), 'duplicates are rejected');
    $widgets[0]->widget_id = 'savings';
    $widgets[0]->enabled = 'false';
    assert_same(null, parse_dashboard_widget_layout($widgets), 'visibility must be a JSON boolean');
});

wallos_test('the dashboard widget migration defaults to null and keeps a saved layout on retry', function () {
    $db = new SQLite3(':memory:');
    $db->exec('CREATE TABLE settings (user_id INTEGER, convert_dashboard_prices BOOLEAN DEFAULT 0)');
    $db->exec('INSERT INTO settings VALUES (1, 1)');
    require WALLOS_ROOT . '/migrations/000081.php';
    $db->exec('INSERT INTO settings (user_id) VALUES (2)');

    assert_same(null, $db->querySingle('SELECT dashboard_widget_layout FROM settings WHERE user_id = 1'),
        'an existing settings row takes the default');
    assert_same(null, $db->querySingle('SELECT dashboard_widget_layout FROM settings WHERE user_id = 2'),
        'a new settings row takes the default');
    assert_same(1, $db->querySingle('SELECT convert_dashboard_prices FROM settings WHERE user_id = 1'),
        'the currency preference survives the migration');

    $db->exec("UPDATE settings SET dashboard_widget_layout = '[]' WHERE user_id = 1");
    require WALLOS_ROOT . '/migrations/000081.php';
    assert_same('[]', $db->querySingle('SELECT dashboard_widget_layout FROM settings WHERE user_id = 1'),
        'rerunning the migration leaves the preference intact');
    $db->close();
});
