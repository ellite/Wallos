<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/subscription_actions.php';

$data = json_decode(file_get_contents("php://input"), true);

$clonedId = wallos_clone_subscription($db, $userId, $data["id"] ?? null);

echo json_encode($clonedId === false
    ? ["success" => false, "message" => translate("error", $i18n)]
    : ["success" => true, "message" => translate('success', $i18n), "id" => $clonedId]);

$db->close();
