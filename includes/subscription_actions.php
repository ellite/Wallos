<?php
// Subscription actions shared by the web endpoints and the API.

require_once __DIR__ . '/logo_cleanup.php';
require_once __DIR__ . '/payment_schedule.php';
require_once __DIR__ . '/subscription_payers.php';
require_once __DIR__ . '/subscription_categories.php';
require_once __DIR__ . '/variable_pricing.php';

/** Returns the id of the copy, or false when the subscription is not the user's or the insert fails. */
function wallos_clone_subscription($db, $userId, $subscriptionId)
{
    $query = "SELECT * FROM subscriptions WHERE id = :id AND user_id = :user_id";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $subscriptionToClone = $result->fetchArray(SQLITE3_ASSOC);
    if ($subscriptionToClone === false) {
        return false;
    }

    $subscriptionToClone['cycle'] = in_array((int)$subscriptionToClone['cycle'], [1, 2, 3, 4, 5], true) ? (int)$subscriptionToClone['cycle'] : 3;
    $subscriptionToClone['frequency'] = max(1, min(366, (int)$subscriptionToClone['frequency']));
    if ($subscriptionToClone['cycle'] === 5) {
        $subscriptionToClone['frequency'] = 1;
        $subscriptionToClone['auto_renew'] = 0;
    }

    $query = "INSERT INTO subscriptions (name, logo, price, currency_id, next_payment, auto_renew, start_date, cycle, frequency, notes, payment_method_id, payer_user_id, category_id, folder_id, notify, url, inactive, notify_days_before, user_id, cancellation_date, replacement_subscription_id, anchor_date, logo_text_color, logo_variant, has_variable_price, price_history_fallback) VALUES (:name, :logo, :price, :currency_id, :next_payment, :auto_renew, :start_date, :cycle, :frequency, :notes, :payment_method_id, :payer_user_id, :category_id, :folder_id, :notify, :url, :inactive, :notify_days_before, :user_id, :cancellation_date, :replacement_subscription_id, :anchor_date, :logo_text_color, :logo_variant, :has_variable_price, :price_history_fallback)";
    $cloneStmt = $db->prepare($query);
    $cloneStmt->bindValue(':name', $subscriptionToClone['name'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':logo', $subscriptionToClone['logo'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':logo_text_color', $subscriptionToClone['logo_text_color'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':logo_variant', $subscriptionToClone['logo_variant'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':price', $subscriptionToClone['price'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':currency_id', $subscriptionToClone['currency_id'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':next_payment', $subscriptionToClone['next_payment'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':auto_renew', $subscriptionToClone['auto_renew'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':start_date', $subscriptionToClone['start_date'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':cycle', $subscriptionToClone['cycle'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':frequency', $subscriptionToClone['frequency'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':notes', $subscriptionToClone['notes'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':payment_method_id', $subscriptionToClone['payment_method_id'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':payer_user_id', $subscriptionToClone['payer_user_id'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':category_id', $subscriptionToClone['category_id'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':folder_id', $subscriptionToClone['folder_id'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':notify', $subscriptionToClone['notify'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':url', $subscriptionToClone['url'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':inactive', $subscriptionToClone['inactive'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':notify_days_before', $subscriptionToClone['notify_days_before'], SQLITE3_INTEGER);
    $cloneStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $cloneStmt->bindValue(':anchor_date', $subscriptionToClone['anchor_date'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':has_variable_price', !empty($subscriptionToClone['has_variable_price']) ? 1 : 0, SQLITE3_INTEGER);
    $cloneStmt->bindValue(':price_history_fallback', $subscriptionToClone['price_history_fallback'] ?? 'previous', SQLITE3_TEXT);
    $cloneStmt->bindValue(':cancellation_date', $subscriptionToClone['cancellation_date'], SQLITE3_TEXT);
    $cloneStmt->bindValue(':replacement_subscription_id', $subscriptionToClone['replacement_subscription_id'], SQLITE3_INTEGER);

    // The copy keeps the monthly price history, written together with the row.
    try {
        $clonedId = save_subscription_with_price_history(
            $db, $cloneStmt, (int) $userId, null,
            price_history_for_subscription($db, (int) $subscriptionToClone['id'])
        );
    } catch (InvalidArgumentException $error) {
        return false;
    }

    if ($clonedId !== null) {
        saveSubscriptionPayers($db, $clonedId, getPayersBySubscription($db, [$subscriptionToClone])[$subscriptionToClone['id']] ?? []);
        saveSubscriptionCategories($db, $clonedId, getCategoriesBySubscription($db, [$subscriptionToClone])[$subscriptionToClone['id']] ?? []);
        return $clonedId;
    }

    return false;
}

/** Returns 'ok', 'not_found', 'invalid_schedule' or 'failed'. Only manual, recurring subscriptions renew. */
function wallos_renew_subscription($db, $userId, $subscriptionId)
{
    $stmt = $db->prepare("SELECT * FROM subscriptions WHERE id = :id AND user_id = :user_id AND auto_renew = 0 AND cycle != 5");
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
    $subscription = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if ($subscription === false) {
        return 'not_found';
    }

    try {
        $next = wallos_advance_payment($subscription['next_payment'], $subscription['frequency'], $subscription['cycle'], new DateTime(), true, $subscription['anchor_date']);
    } catch (Throwable $e) {
        return 'invalid_schedule';
    }

    $anchorDate = wallos_current_anchor($subscription['anchor_date'], $subscription['next_payment']);

    $stmt = $db->prepare("UPDATE subscriptions SET next_payment = :next, anchor_date = :anchor WHERE id = :id AND user_id = :user_id");
    $stmt->bindValue(':next', $next->format('Y-m-d'), SQLITE3_TEXT);
    $stmt->bindValue(':anchor', $anchorDate, SQLITE3_TEXT);
    $stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
    $stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);

    return $stmt->execute() ? 'ok' : 'failed';
}

/** Returns the number of subscriptions changed, or false when the request is refused. */
function wallos_bulk_edit_subscriptions($db, $userId, $ids, $action, $value, $logoDir)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
    $value = $value !== null ? (int) $value : null;

    if (empty($ids)) {
        return false;
    }

    // The ids are integers at this point, so they can go into the IN list as they are.
    $idList = implode(',', $ids);

    $stmt = $db->prepare("SELECT COUNT(*) AS count FROM subscriptions WHERE id IN ($idList) AND user_id = :userId");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if ((int) $row['count'] !== count($ids)) {
        return false;
    }

    $updates = [
        'enable_notifications' => "notify = 1",
        'disable_notifications' => "notify = 0",
        'set_notify_days' => "notify = 1, notify_days_before = :value",
        'set_category' => "category_id = :value",
        'set_payment_method' => "payment_method_id = :value",
    ];

    if ($action === 'set_notify_days' && ($value === null || $value < -1 || $value > 180)) {
        return false;
    }

    if ($action === 'set_category' || $action === 'set_payment_method') {
        $query = $action === 'set_category'
            ? "SELECT id FROM categories WHERE id = :id AND user_id = :userId"
            : "SELECT id FROM payment_methods WHERE id = :id AND user_id = :userId AND enabled = 1";
        $stmt = $db->prepare($query);
        $stmt->bindValue(':id', $value, SQLITE3_INTEGER);
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        if ($stmt->execute()->fetchArray(SQLITE3_ASSOC) === false) {
            return false;
        }
    }

    if (isset($updates[$action])) {
        $stmt = $db->prepare("UPDATE subscriptions SET " . $updates[$action] . " WHERE id IN ($idList) AND user_id = :userId");
        if (strpos($updates[$action], ':value') !== false) {
            $stmt->bindValue(':value', $value, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        if (!$stmt->execute()) {
            return false;
        }

        // The subscription_categories rows are the full list the filter and the
        // statistics read, category_id is only the first of them: replace them.
        if ($action === 'set_category') {
            foreach ($ids as $subscriptionId) {
                saveSubscriptionCategories($db, $subscriptionId, [$value]);
            }
        }
    } elseif ($action === 'delete') {
        // Same clean up as endpoints/subscription/delete.php, for each subscription.
        $logos = [];
        $stmt = $db->prepare("SELECT logo, logo_variant FROM subscriptions WHERE id IN ($idList) AND user_id = :userId");
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $logos[] = $row['logo'];
            $logos[] = $row['logo_variant'];
        }

        // Subscription ids can be reused by SQLite, so the payer and category rows
        // of a deleted subscription must not be left behind for the next one.
        foreach (['subscription_payers', 'subscription_categories'] as $table) {
            $stmt = $db->prepare("DELETE FROM $table WHERE subscription_id IN (SELECT id FROM subscriptions WHERE id IN ($idList) AND user_id = :userId)");
            $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $stmt->execute();
        }

        $stmt = $db->prepare("DELETE FROM subscriptions WHERE id IN ($idList) AND user_id = :userId");
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        if (!$stmt->execute()) {
            return false;
        }

        $stmt = $db->prepare("UPDATE subscriptions SET replacement_subscription_id = NULL WHERE replacement_subscription_id IN ($idList) AND user_id = :userId");
        $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
        $stmt->execute();

        foreach (array_unique($logos) as $logo) {
            deleteLogoFileIfUnused($db, $logo, $logoDir);
        }
    } else {
        return false;
    }

    return count($ids);
}
