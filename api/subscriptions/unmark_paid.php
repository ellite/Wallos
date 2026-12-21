<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- id / subscription_id: the ID of the subscription (required).

Clears the paid status set by mark_paid. One-time purchases (cycle = 5) are refused.
Returns: success, title, message.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);
$subscriptionId = (int) ($_POST['id'] ?? $_POST['subscription_id'] ?? $_POST['subscriptionId'] ?? 0);

$stmt = $db->prepare('UPDATE subscriptions SET paid_at = NULL WHERE id = :id AND user_id = :userId AND cycle != 5');
$stmt->bindValue(':id', $subscriptionId, SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
if (!$stmt->execute()) {
    wallos_api_respond(false, 'Database error', ['message' => 'Failed to update subscription.']);
}
if ($db->changes() === 0) {
    wallos_api_respond(false, 'Subscription not found', ['message' => 'Subscription not found, does not belong to you, or is a one-time purchase.']);
}

wallos_api_respond(true, 'Subscription unmarked as paid', ['message' => 'Paid status removed.']);
