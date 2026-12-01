<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/currency_rates.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/upcoming_incomes.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "title" => "Invalid request method", "message" => "Only GET and POST requests are supported."]);
    exit;
}

$apiKey = $_REQUEST['api_key'] ?? $_REQUEST['apiKey'] ?? null;
$incomeId = $_REQUEST['id'] ?? $_REQUEST['income_id'] ?? $_REQUEST['incomeId'] ?? null;

if (!$apiKey || !$incomeId) {
    echo json_encode(["success" => false, "title" => "Missing parameters", "message" => "Both API key and income ID are required."]);
    exit;
}

$incomeId = intval($incomeId);
$stmt = $db->prepare("SELECT * FROM user WHERE api_key = :apiKey");
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

if (!$user) {
    echo json_encode(["success" => false, "title" => "Invalid API key", "message" => "Unauthorized access."]);
    exit;
}

$userId = $user['id'];
$userCurrencyId = $user['main_currency'];

$incStmt = $db->prepare("SELECT * FROM incomes WHERE id = :incomeId AND user_id = :userId");
$incStmt->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
$incStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$income = $incStmt->execute()->fetchArray(SQLITE3_ASSOC);

if (!$income) {
    echo json_encode(["success" => false, "title" => "Income not found", "message" => "Income not found or does not belong to you."]);
    exit;
}

$catStmt = $db->prepare("SELECT name FROM categories WHERE id = :categoryId AND user_id = :userId");
$catStmt->bindValue(':categoryId', $income['category_id'], SQLITE3_INTEGER);
$catStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$categoryRow = $catStmt->execute()->fetchArray(SQLITE3_ASSOC);
$income['category_name'] = $categoryRow ? $categoryRow['name'] : 'No category';

$income['category_ids'] = getCategoriesByIncome($db, [$income])[$income['id']] ?? [];
$income['category_names'] = [];
foreach ($income['category_ids'] as $cid) {
    $namesStmt = $db->prepare("SELECT name FROM categories WHERE id = :cid AND user_id = :userId");
    $namesStmt->bindValue(':cid', $cid, SQLITE3_INTEGER);
    $namesStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $nameRow = $namesStmt->execute()->fetchArray(SQLITE3_ASSOC);
    $income['category_names'][] = $nameRow ? $nameRow['name'] : 'No category';
}

$payerStmt = $db->prepare("SELECT name FROM household WHERE id = :payerId AND user_id = :userId");
$payerStmt->bindValue(':payerId', $income['payer_user_id'], SQLITE3_INTEGER);
$payerStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$payerRow = $payerStmt->execute()->fetchArray(SQLITE3_ASSOC);
$income['payer_user_name'] = $payerRow ? $payerRow['name'] : 'Unknown member';

$income['payer_user_ids'] = getPayersByIncome($db, [$income])[$income['id']] ?? [];
$income['payer_user_names'] = [];
foreach ($income['payer_user_ids'] as $pid) {
    $namesStmt = $db->prepare("SELECT name FROM household WHERE id = :pid AND user_id = :userId");
    $namesStmt->bindValue(':pid', $pid, SQLITE3_INTEGER);
    $namesStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $nameRow = $namesStmt->execute()->fetchArray(SQLITE3_ASSOC);
    $income['payer_user_names'][] = $nameRow ? $nameRow['name'] : 'Unknown member';
}

$pmStmt = $db->prepare("SELECT name FROM payment_methods WHERE id = :pmId AND (user_id = :userId OR user_id = 0 OR user_id IS NULL)");
$pmStmt->bindValue(':pmId', $income['payment_method_id'], SQLITE3_INTEGER);
$pmStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$pmRow = $pmStmt->execute()->fetchArray(SQLITE3_ASSOC);
$income['payment_method_name'] = $pmRow ? $pmRow['name'] : 'Unknown payment method';
$income['received'] = isIncomeReceived($income['paid_at'] ?? null, $income['cycle'], $income['frequency'], $income['next_payment'], $income['auto_renew'] ?? 1) ? 1 : 0;

if (isset($_REQUEST['convert_currency']) && $_REQUEST['convert_currency'] === 'true' && $income['currency_id'] != $userCurrencyId) {
    $updateStmt = $db->prepare("SELECT * FROM last_exchange_update WHERE user_id = :userId");
    $updateStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $lastExchangeUpdate = $updateStmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!empty($lastExchangeUpdate['date'])) {
        $income['price'] = wallos_convert_price($income['price'], $income['currency_id'], $db, $userId);
    }
}

echo json_encode([
    "success" => true,
    "title" => "income",
    "income" => $income,
    "notes" => []
]);
$db->close();
