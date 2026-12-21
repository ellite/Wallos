<?php
require_once __DIR__ . '/../../includes/final_payment.php';
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/subscription_actions.php';

$data = json_decode(file_get_contents("php://input"), true);

$subscriptionId = $data["id"] ?? null;
$status = wallos_renew_subscription($db, $userId, $subscriptionId);

if ($status === 'invalid_schedule') {
    http_response_code(400);
    die(json_encode(['success' => false, 'message' => 'Invalid subscription payment schedule.']));
}

if ($status === 'after_final_payment') {
    die(json_encode(['success' => false, 'message' => translate('final_payment_help', $i18n)]));
}

echo json_encode($status === 'ok'
    ? ["success" => true, "message" => translate('success', $i18n), "id" => $subscriptionId]
    : ["success" => false, "message" => translate("error", $i18n)]);
