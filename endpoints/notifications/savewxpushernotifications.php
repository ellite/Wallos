<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once __DIR__ . '/../../includes/wxpusher.php';

$data = json_decode(file_get_contents('php://input'), true);
$spt = wxpusher_token($db, $userId, $data['spt'] ?? '');
if (!$spt || !in_array($data['enabled'] ?? null, [0, 1, false, true], true)) {
    echo json_encode(['success' => false, 'message' => translate('fill_mandatory_fields', $i18n)]);
    exit;
}

$saved = wxpusher_save($db, $userId, (int) $data['enabled'], $spt);
echo json_encode([
    'success' => $saved,
    'message' => translate($saved ? 'notifications_settings_saved' : 'error_saving_notifications', $i18n)
]);
