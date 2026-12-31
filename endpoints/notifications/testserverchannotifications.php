<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/serverchan_helper.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$enabled = $data["enabled"] ?? 0;
$sendkey = trim((string) ($data["sendkey"] ?? ""));

if (!$enabled || $sendkey === "") {
    echo json_encode([
        "success" => false,
        "message" => translate('fill_mandatory_fields', $i18n)
    ]);
    exit;
}

$title = 'Wallos Notification Test';
$body = 'This is a test notification from Wallos via Serverchan.';

try {
    $result = serverchan_send($title, $body, $sendkey);
} catch (\InvalidArgumentException $e) {
    echo json_encode([
        "success" => false,
        "message" => translate('notification_failed', $i18n) . ": " . $e->getMessage()
    ]);
    exit;
}

$info = json_decode($result['body'], true);
$code = (is_array($info) && array_key_exists('code', $info)) ? $info['code'] : null;
if ($result['ok'] && $code === 0) {
    echo json_encode([
        "success" => true,
        "message" => translate('notification_sent_successfuly', $i18n)
    ]);
} else {
    echo json_encode([
        "success" => false,
        "message" => translate('notification_failed', $i18n)
    ]);
}