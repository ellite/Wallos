<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/subscription_actions.php';

$data = json_decode(file_get_contents("php://input"), true);

$value = isset($data['value']) ? (int) $data['value'] : null;
$count = wallos_bulk_edit_subscriptions($db, $userId, $data['ids'] ?? [], $data['action'] ?? '', $value, '../../images/uploads/logos/');

echo json_encode($count === false
    ? ["success" => false, "message" => translate("error", $i18n)]
    : ["success" => true, "count" => $count]);
$db->close();
