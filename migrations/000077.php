<?php

// "No category" (the account's oldest category) was kept when another category
// was picked, often as the primary one. Drop it wherever there is another.

$db->exec('DELETE FROM subscription_categories
           WHERE category_id IN (SELECT MIN(id) FROM categories GROUP BY user_id)
             AND subscription_id IN (SELECT subscription_id FROM subscription_categories
                                     GROUP BY subscription_id HAVING COUNT(*) > 1)');

// The primary category is the first of those that are left.
$db->exec('UPDATE subscriptions SET category_id = (
               SELECT category_id FROM subscription_categories
               WHERE subscription_id = subscriptions.id ORDER BY rowid LIMIT 1)
           WHERE category_id IN (SELECT MIN(id) FROM categories GROUP BY user_id)
             AND id IN (SELECT subscription_id FROM subscription_categories)');

?>
