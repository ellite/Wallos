<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/user_data_transfer.php';

header('Content-Type: application/json; charset=UTF-8');

if (getenv('DEMO_MODE')) {
    http_response_code(403);
    die(json_encode(['success' => false, 'message' => 'Not available on Demo Mode']));
}

$fail = function ($detail = '') use ($i18n) {
    die(json_encode(['success' => false, 'message' => trim(translate('import_data_failed', $i18n) . ' ' . $detail)]));
};

$file = $_FILES['file'] ?? null;
if ($file === null || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > WALLOS_DATA_MAX_BYTES) {
    $fail();
}

$logoDir = '../../images/uploads/logos/';
if (!is_dir($logoDir)) {
    mkdir($logoDir, 0777, true);
}

try {
    $summary = wallos_import_user_data($db, $userId, file_get_contents($file['tmp_name']), $logoDir);
} catch (WallosImportException $error) {
    $fail($error->getMessage());
} catch (Throwable $error) {
    error_log('Wallos data import failed for user ' . (int) $userId . ': ' . $error->getMessage());
    $fail();
}

// The currencies were replaced, and the session remembers the main one.
$_SESSION['main_currency'] = $db->querySingle('SELECT main_currency FROM user WHERE id = ' . (int) $userId);

$message = strtr(translate('import_data_success', $i18n), ['{added}' => $summary['added']['subscriptions']]);
echo json_encode(['success' => true, 'message' => trim($message . ' ' . implode(' ', $summary['notes']))]);
