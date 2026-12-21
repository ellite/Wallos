<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- ids: subscription IDs, comma separated (1,2) or as an array (ids[]=1&ids[]=2).
- action: enable_notifications, disable_notifications, set_notify_days, set_category, set_payment_method or delete.
- value: days (-1 to 180) for set_notify_days, the ID for set_category and set_payment_method.

The whole request is refused if any ID does not belong to you.
Returns: success, title, message and, on success, count.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/subscription_actions.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);

$ids = $_POST['ids'] ?? [];
$ids = is_array($ids) ? $ids : explode(',', $ids);
$action = (string) ($_POST['action'] ?? '');
$value = isset($_POST['value']) && $_POST['value'] !== '' ? $_POST['value'] : null;
if ($value === null && in_array($action, ['set_notify_days', 'set_category', 'set_payment_method'], true)) {
    wallos_api_respond(false, 'Missing parameter', ['message' => 'Parameter "value" is required for this action.']);
}

$count = wallos_bulk_edit_subscriptions($db, $userId, $ids, $action, $value, '../../images/uploads/logos/');
if ($count === false) {
    wallos_api_respond(false, 'Bulk edit refused', ['message' => 'Check the IDs, action and value.']);
}

wallos_api_respond(true, 'Subscriptions updated', ['count' => $count, 'message' => 'Bulk action applied.']);
