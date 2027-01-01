<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- id / subscription_id: the ID of the subscription (required).

Moves the next payment date of a manually renewed, recurring subscription forward.
Returns: success, title, message.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/subscription_actions.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);
$subscriptionId = (int) ($_POST['id'] ?? $_POST['subscription_id'] ?? $_POST['subscriptionId'] ?? 0);

$messages = [
    'not_found' => ['Subscription not found', 'Subscription not found, does not belong to you, or cannot be renewed manually.'],
    'invalid_schedule' => ['Invalid schedule', 'Invalid subscription payment schedule.'],
    'after_final_payment' => ['Final payment date reached', 'Renewing would schedule a payment after the final payment date.'],
    'failed' => ['Database error', 'Failed to renew subscription.'],
];

$status = wallos_renew_subscription($db, $userId, $subscriptionId);
if ($status !== 'ok') {
    wallos_api_respond(false, $messages[$status][0], ['message' => $messages[$status][1]]);
}

wallos_api_respond(true, 'Subscription renewed', ['message' => 'Subscription renewed successfully.']);
