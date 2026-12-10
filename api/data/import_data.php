<?php
/*
This API Endpoint accepts POST requests only.
Parameters:
- api_key: the API key of the user (required).
- file: the export document as a multipart upload, or
- data: the same document as a form field.

REPLACES the account's data: subscriptions, currencies and the main currency,
categories, payment methods, household, folders, budgets and cost history are
removed and taken from the document. Export first to keep a copy. A document with
any invalid record is refused as a whole and changes nothing. Maximum size 20 MB.

Returns: success, title, message and, on success, added (counts per list),
removed_subscriptions and notes.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();
require_once '../../includes/api_helpers.php';
require_once '../../includes/user_data_transfer.php';

header('Content-Type: application/json; charset=UTF-8');

wallos_api_require_post();
$userId = wallos_api_user_id($db, $_POST);

$json = $_POST['data'] ?? null;
if (isset($_FILES['file'])) {
    if ($_FILES['file']['error'] !== UPLOAD_ERR_OK || $_FILES['file']['size'] > WALLOS_DATA_MAX_BYTES) {
        wallos_api_respond(false, 'Upload failed', ['message' => 'The file could not be uploaded or is larger than 20 MB.']);
    }
    $json = file_get_contents($_FILES['file']['tmp_name']);
}
if (!is_string($json) || $json === '') {
    wallos_api_respond(false, 'Missing parameter', ['message' => 'Send the export as "file" or "data".']);
}

$logoDir = '../../images/uploads/logos/';
if (!is_dir($logoDir)) {
    mkdir($logoDir, 0777, true);
}

try {
    $summary = wallos_import_user_data($db, $userId, $json, $logoDir);
} catch (WallosImportException $error) {
    wallos_api_respond(false, 'Invalid import file', ['message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('Wallos data import failed for user ' . $userId . ': ' . $error->getMessage());
    wallos_api_respond(false, 'Import failed', ['message' => 'Nothing was imported.']);
}

wallos_api_respond(true, 'Data imported', $summary + ['message' => 'Import finished.']);
