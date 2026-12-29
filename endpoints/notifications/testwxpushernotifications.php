<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once __DIR__ . '/../../includes/wxpusher.php';

$data = json_decode(file_get_contents('php://input'), true);
$spt = wxpusher_token($db, $userId, $data['spt'] ?? '');
if (!$spt || !in_array($data['enabled'] ?? null, [1, true], true)) {
    echo json_encode(['success' => false, 'message' => translate('fill_mandatory_fields', $i18n)]);
    exit;
}

$sent = wxpusher_send($spt, translate('wallos_notification', $i18n) . ' - ' . translate('test', $i18n));
echo json_encode([
    'success' => $sent,
    'message' => translate($sent ? 'notification_sent_successfuly' : 'notification_failed', $i18n)
]);
