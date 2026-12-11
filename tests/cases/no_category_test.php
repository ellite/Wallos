<?php
/*
  "No category", the account's oldest category, never goes with another one.
*/

require_once WALLOS_ROOT . '/includes/subscription_categories.php';

wallos_test('"No category" is dropped next to other categories, in new saves and old rows', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'bob');
    $db->exec('DELETE FROM categories WHERE user_id = 2');
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (900, 'No category', 2), (901, 'Video', 2), (902, 'Music', 2)");

    assert_same([901, 902], withoutNoCategory($db, 2, [900, 901, 902]), 'dropped when there are others');
    assert_same([900], withoutNoCategory($db, 2, [900]), 'kept on its own');
    assert_same([], withoutNoCategory($db, 2, []), 'nothing stays nothing');

    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, user_id, category_id)
               VALUES (950, 'Both', 1, 1, '2026-12-01', 3, 1, 2, 900), (951, 'Neither', 1, 1, '2026-12-01', 3, 1, 2, 900)");
    saveSubscriptionCategories($db, 950, [900, 902, 901]);
    saveSubscriptionCategories($db, 951, [900]);

    require WALLOS_ROOT . '/migrations/000077.php';
    require WALLOS_ROOT . '/migrations/000077.php';

    $found = getCategoriesBySubscription($db, [['id' => 950], ['id' => 951]]);
    assert_same([902, 901], $found[950], 'the migration removes it');
    assert_same(902, $db->querySingle('SELECT category_id FROM subscriptions WHERE id = 950'), 'the first one left becomes primary');
    assert_same([900], $found[951], 'on its own it stays');

    $db->close();
});
