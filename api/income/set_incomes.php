<?php
error_reporting(E_ERROR | E_PARSE);
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/inputvalidation.php';
require_once '../../includes/logo_cleanup.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'title' => 'Invalid request method', 'message' => 'Only POST requests are allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonData = json_decode($rawBody, true);
$payload = is_array($jsonData) ? $jsonData : $_POST;

$apiKey = $payload['api_key'] ?? $payload['apiKey'] ?? $_POST['api_key'] ?? $_POST['apiKey'] ?? null;
if (!$apiKey) {
    echo json_encode(['success' => false, 'title' => 'Missing API key', 'message' => 'API key is required.']);
    exit;
}

$stmt = $db->prepare("SELECT * FROM user WHERE api_key = :apiKey");
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if (!$user) {
    echo json_encode(['success' => false, 'title' => 'Unauthorized', 'message' => 'Invalid API key.']);
    exit;
}

$userId = (int) $user['id'];
$action = $payload['action'] ?? null;
if (!$action || !in_array($action, ['add', 'edit', 'delete'], true)) {
    echo json_encode(['success' => false, 'title' => 'Invalid action', 'message' => 'Action must be "add", "edit", or "delete".']);
    exit;
}

if ($action === 'delete') {
    $incomeId = intval($payload['id'] ?? $payload['income_id'] ?? 0);
    if ($incomeId <= 0) {
        echo json_encode(['success' => false, 'title' => 'Missing ID', 'message' => 'Income ID is required for delete.']);
        exit;
    }

    $existingStmt = $db->prepare("SELECT id, logo, logo_variant FROM incomes WHERE id = :id AND user_id = :userId");
    $existingStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
    $existingStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $existing = $existingStmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$existing) {
        echo json_encode(['success' => false, 'title' => 'Income not found', 'message' => 'Income not found or does not belong to you.']);
        exit;
    }

    foreach (['income_payers', 'income_categories'] as $table) {
        $delRel = $db->prepare("DELETE FROM $table WHERE income_id = :id");
        $delRel->bindValue(':id', $incomeId, SQLITE3_INTEGER);
        $delRel->execute();
    }

    $delStmt = $db->prepare("DELETE FROM incomes WHERE id = :id AND user_id = :userId");
    $delStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
    $delStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $delStmt->execute();

    $clrStmt = $db->prepare("UPDATE incomes SET replacement_income_id = NULL WHERE replacement_income_id = :id AND user_id = :userId");
    $clrStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
    $clrStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $clrStmt->execute();

    deleteLogoFileIfUnused($db, $existing['logo'], '../../images/uploads/logos/');
    deleteLogoFileIfUnused($db, $existing['logo_variant'], '../../images/uploads/logos/');

    echo json_encode(['success' => true, 'title' => 'Income deleted', 'message' => 'Income deleted successfully.']);
    $db->close();
    exit;
}

$existing = null;
$incomeId = intval($payload['id'] ?? $payload['income_id'] ?? 0);
if ($action === 'edit') {
    if ($incomeId <= 0) {
        echo json_encode(['success' => false, 'title' => 'Missing ID', 'message' => 'Income ID is required for edit.']);
        exit;
    }
    $existingStmt = $db->prepare("SELECT * FROM incomes WHERE id = :id AND user_id = :userId");
    $existingStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
    $existingStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $existing = $existingStmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$existing) {
        echo json_encode(['success' => false, 'title' => 'Income not found', 'message' => 'Income not found or does not belong to you.']);
        exit;
    }
}

$name = isset($payload['name']) ? validate($payload['name']) : ($existing['name'] ?? '');
$price = isset($payload['price']) ? (float) $payload['price'] : (isset($existing['price']) ? (float) $existing['price'] : null);
$currencyId = isset($payload['currency_id']) ? (int) $payload['currency_id'] : (int) ($existing['currency_id'] ?? $user['main_currency']);
$cycle = isset($payload['cycle']) ? (int) $payload['cycle'] : (int) ($existing['cycle'] ?? 3);
$frequency = isset($payload['frequency']) ? (int) $payload['frequency'] : (int) ($existing['frequency'] ?? 1);
$nextPayment = $payload['next_payment'] ?? ($existing['next_payment'] ?? '');
$startDate = $payload['start_date'] ?? ($existing['start_date'] ?? date('Y-m-d'));
$autoRenew = isset($payload['auto_renew']) ? ((int) $payload['auto_renew'] ? 1 : 0) : (int) ($existing['auto_renew'] ?? 1);

if ($name === '' || $price === null || !wallos_valid_payment_date($nextPayment) || !validate_frequency($cycle, 1, 5)) {
    echo json_encode(['success' => false, 'title' => 'Invalid parameters', 'message' => 'Valid name, price, cycle (1-5), and next_payment (YYYY-MM-DD) are required.']);
    exit;
}

if ($cycle === 5) {
    $frequency = 1;
} elseif (!validate_frequency($frequency)) {
    echo json_encode(['success' => false, 'title' => 'Invalid frequency', 'message' => 'Frequency must be between 1 and 366.']);
    exit;
}

$defaultCategoryStmt = $db->prepare("SELECT id FROM categories WHERE user_id = :userId ORDER BY id ASC LIMIT 1");
$defaultCategoryStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$defaultCatRow = $defaultCategoryStmt->execute()->fetchArray(SQLITE3_ASSOC);

$defaultPayerStmt = $db->prepare("SELECT id FROM household WHERE user_id = :userId ORDER BY id ASC LIMIT 1");
$defaultPayerStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$defaultPayerRow = $defaultPayerStmt->execute()->fetchArray(SQLITE3_ASSOC);

$defaultPmStmt = $db->prepare("SELECT id FROM payment_methods WHERE user_id = :userId ORDER BY id ASC LIMIT 1");
$defaultPmStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$defaultPmRow = $defaultPmStmt->execute()->fetchArray(SQLITE3_ASSOC);

$categoryIds = isset($payload['category_id'])
    ? parsePayerIds($payload['category_id'])
    : ($existing ? (getCategoriesByIncome($db, [$existing])[$existing['id']] ?? []) : ($defaultCatRow ? [(int) $defaultCatRow['id']] : []));
$payerIds = isset($payload['payer_user_id'])
    ? parsePayerIds($payload['payer_user_id'])
    : ($existing ? (getPayersByIncome($db, [$existing])[$existing['id']] ?? []) : ($defaultPayerRow ? [(int) $defaultPayerRow['id']] : []));

$categoryId = $categoryIds[0] ?? null;
$payerUserId = $payerIds[0] ?? null;
$paymentMethodId = isset($payload['payment_method_id']) ? (int) $payload['payment_method_id'] : (int) ($existing['payment_method_id'] ?? ($defaultPmRow['id'] ?? 1));
$folderId = array_key_exists('folder_id', $payload) ? ($payload['folder_id'] ? (int) $payload['folder_id'] : null) : ($existing['folder_id'] ?? null);

$currCheck = $db->prepare("SELECT id FROM currencies WHERE id = :id AND user_id = :userId");
$currCheck->bindValue(':id', $currencyId, SQLITE3_INTEGER);
$currCheck->bindValue(':userId', $userId, SQLITE3_INTEGER);
if (!$currCheck->execute()->fetchArray()) {
    echo json_encode(['success' => false, 'title' => 'Invalid currency', 'message' => 'Currency does not belong to you.']);
    exit;
}

if (!categoriesBelongToUser($db, $userId, $categoryIds) || !payersBelongToUser($db, $userId, $payerIds)) {
    echo json_encode(['success' => false, 'title' => 'Invalid relation', 'message' => 'Category or household member does not belong to you.']);
    exit;
}

$notes = isset($payload['notes']) ? validate_markdown($payload['notes']) : ($existing['notes'] ?? '');
$url = isset($payload['url']) ? validate($payload['url']) : ($existing['url'] ?? '');
$notify = isset($payload['notify']) ? ((int) $payload['notify'] ? 1 : 0) : (isset($payload['notifications']) ? ((int) $payload['notifications'] ? 1 : 0) : (int) ($existing['notify'] ?? 0));
$notifyDaysBefore = isset($payload['notify_days_before']) ? (int) $payload['notify_days_before'] : (int) ($existing['notify_days_before'] ?? -1);
$inactive = isset($payload['inactive']) ? ((int) $payload['inactive'] ? 1 : 0) : (int) ($existing['inactive'] ?? 0);
$cancellationDate = $payload['cancellation_date'] ?? ($existing['cancellation_date'] ?? null);
$replacementIncomeId = $payload['replacement_income_id'] ?? ($existing['replacement_income_id'] ?? null);
if (!$inactive || !$replacementIncomeId) {
    $replacementIncomeId = null;
}

if ($action === 'add') {
    $initialPaidAt = ($cycle === 5 && $autoRenew === 1 && $nextPayment <= date('Y-m-d')) ? $nextPayment : null;
    $stmt = $db->prepare("INSERT INTO incomes (
        name, logo, price, currency_id, next_payment, cycle, frequency, notes,
        payment_method_id, payer_user_id, category_id, folder_id, notify, inactive, url,
        notify_days_before, user_id, cancellation_date, replacement_income_id,
        auto_renew, start_date, paid_at
    ) VALUES (
        :name, '', :price, :currencyId, :nextPayment, :cycle, :frequency, :notes,
        :paymentMethodId, :payerUserId, :categoryId, :folderId, :notify, :inactive, :url,
        :notifyDaysBefore, :userId, :cancellationDate, :replacementIncomeId,
        :autoRenew, :startDate, :paidAt
    )");
    $stmt->bindValue(':paidAt', $initialPaidAt, SQLITE3_TEXT);
} else {
    $stmt = $db->prepare("UPDATE incomes SET
        name = :name,
        price = :price,
        currency_id = :currencyId,
        next_payment = :nextPayment,
        cycle = :cycle,
        frequency = :frequency,
        notes = :notes,
        payment_method_id = :paymentMethodId,
        payer_user_id = :payerUserId,
        category_id = :categoryId,
        folder_id = :folderId,
        notify = :notify,
        inactive = :inactive,
        url = :url,
        notify_days_before = :notifyDaysBefore,
        cancellation_date = :cancellationDate,
        replacement_income_id = :replacementIncomeId,
        auto_renew = :autoRenew,
        start_date = :startDate
    WHERE id = :id AND user_id = :userId");
    $stmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
}

$stmt->bindValue(':name', $name, SQLITE3_TEXT);
$stmt->bindValue(':price', $price, SQLITE3_FLOAT);
$stmt->bindValue(':currencyId', $currencyId, SQLITE3_INTEGER);
$stmt->bindValue(':nextPayment', $nextPayment, SQLITE3_TEXT);
$stmt->bindValue(':cycle', $cycle, SQLITE3_INTEGER);
$stmt->bindValue(':frequency', $frequency, SQLITE3_INTEGER);
$stmt->bindValue(':notes', $notes, SQLITE3_TEXT);
$stmt->bindValue(':paymentMethodId', $paymentMethodId, SQLITE3_INTEGER);
$stmt->bindValue(':payerUserId', $payerUserId, SQLITE3_INTEGER);
$stmt->bindValue(':categoryId', $categoryId, SQLITE3_INTEGER);
$stmt->bindValue(':folderId', $folderId, SQLITE3_INTEGER);
$stmt->bindValue(':notify', $notify, SQLITE3_INTEGER);
$stmt->bindValue(':inactive', $inactive, SQLITE3_INTEGER);
$stmt->bindValue(':url', $url, SQLITE3_TEXT);
$stmt->bindValue(':notifyDaysBefore', $notifyDaysBefore, SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$stmt->bindValue(':cancellationDate', $cancellationDate, SQLITE3_TEXT);
$stmt->bindValue(':replacementIncomeId', $replacementIncomeId, SQLITE3_INTEGER);
$stmt->bindValue(':autoRenew', $autoRenew, SQLITE3_INTEGER);
$stmt->bindValue(':startDate', $startDate, SQLITE3_TEXT);

if ($stmt->execute()) {
    $savedId = $action === 'add' ? $db->lastInsertRowID() : $incomeId;
    saveIncomePayers($db, $savedId, $payerIds);
    saveIncomeCategories($db, $savedId, $categoryIds);
    $resPayload = [
        'success' => true,
        'title' => $action === 'add' ? 'Income added' : 'Income updated',
        'message' => $action === 'add' ? 'Income added successfully.' : 'Income updated successfully.',
    ];
    if ($action === 'add') {
        $resPayload['incomeId'] = $savedId;
    }
    echo json_encode($resPayload);
} else {
    echo json_encode(['success' => false, 'title' => 'Database error', 'message' => $db->lastErrorMsg()]);
}
$db->close();
