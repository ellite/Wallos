<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/ssrf_helper.php';
require_once '../../includes/ai_settings.php';

$data = json_decode(file_get_contents('php://input'), true);
try {
    $providers = ai_validate_providers($data, $db, $i18n, $userId);
    $enabled = !empty($data['ai_enabled']);
    $ids = ai_store_providers($db, $userId, $providers, $data['active_provider'] ?? null,
        $enabled, $data['ai_run_schedule'] ?? 'manual');
    echo json_encode(['success' => true, 'message' => translate('success', $i18n),
        'enabled' => $enabled && count($providers) > 0, 'provider_ids' => $ids]);
} catch (InvalidArgumentException $error) {
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('[Wallos AI] Could not save providers for user ' . (int) $userId);
    echo json_encode(['success' => false, 'message' => translate('error', $i18n)]);
}
