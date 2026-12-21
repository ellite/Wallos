<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- id / subscription_id: the ID of the subscription (required).

Returns: success, title, message and, on success, subscriptionId (the copy).
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/subscription_actions.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);
$subscriptionId = (int) ($_POST['id'] ?? $_POST['subscription_id'] ?? $_POST['subscriptionId'] ?? 0);

$clonedId = wallos_clone_subscription($db, $userId, $subscriptionId);
if ($clonedId === false) {
    wallos_api_respond(false, 'Subscription not found', ['message' => 'Subscription not found or could not be cloned.']);
}

wallos_api_respond(true, 'Subscription cloned', ['subscriptionId' => $clonedId, 'message' => 'Subscription cloned successfully.']);
