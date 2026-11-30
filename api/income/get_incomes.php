<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/currency_rates.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/upcoming_incomes.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "title" => "Invalid request method"]);
    exit;
}

$apiKey = $_REQUEST['api_key'] ?? $_REQUEST['apiKey'] ?? null;
if (!$apiKey) {
    echo json_encode(["success" => false, "title" => "Missing parameters"]);
    exit;
}

$stmt = $db->prepare("SELECT * FROM user WHERE api_key = :apiKey");
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if (!$user) {
    echo json_encode(["success" => false, "title" => "Invalid API key"]);
    exit;
}

$userId = $user['id'];
$userCurrencyId = $user['main_currency'];

$stmt = $db->prepare("SELECT * FROM last_exchange_update WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$lastExchangeUpdate = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
$canConvertCurrency = !empty($lastExchangeUpdate['date']);

$categories = [];
$stmt = $db->prepare("SELECT * FROM categories WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
while ($c = $res->fetchArray(SQLITE3_ASSOC)) {
    $categories[$c['id']] = $c['name'];
}

$members = [];
$stmt = $db->prepare("SELECT * FROM household WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
while ($m = $res->fetchArray(SQLITE3_ASSOC)) {
    $members[$m['id']] = $m['name'];
}

$paymentMethods = [];
$stmt = $db->prepare("SELECT * FROM payment_methods WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
while ($pm = $res->fetchArray(SQLITE3_ASSOC)) {
    $paymentMethods[$pm['id']] = $pm['name'];
}

$sort = $_REQUEST['sort'] ?? 'next_payment';
$allowedSortCriteria = ['name', 'id', 'next_payment', 'price', 'payer_user_id', 'category_id', 'payment_method_id', 'inactive', 'alphanumeric'];
$order = ($sort === "price" || $sort === "id") ? "DESC" : "ASC";
if ($sort === "alphanumeric") {
    $sort = "name";
}
if (!in_array($sort, $allowedSortCriteria, true)) {
    $sort = "next_payment";
}

$params = [':userId' => $userId];
$sql = "SELECT * FROM incomes WHERE user_id = :userId";

if (isset($_REQUEST['member'])) {
    $sql .= " AND " . incomePayerFilterCondition(explode(',', $_REQUEST['member']), $params);
}
if (isset($_REQUEST['category'])) {
    $sql .= " AND " . incomeCategoryFilterCondition(explode(',', $_REQUEST['category']), $params);
}
if (isset($_REQUEST['payment'])) {
    $paymentIds = explode(',', $_REQUEST['payment']);
    $placeholders = array_map(fn($k) => ":payment{$k}", array_keys($paymentIds));
    $sql .= " AND payment_method_id IN (" . implode(',', $placeholders) . ")";
    foreach ($paymentIds as $k => $pid) {
        $params[":payment{$k}"] = intval($pid);
    }
}
if (isset($_REQUEST['state']) && $_REQUEST['state'] !== "") {
    $sql .= " AND inactive = :inactive";
    $params[':inactive'] = intval($_REQUEST['state']);
}

$orderByClauses = [];
if (isset($_REQUEST['disabled_to_bottom']) && $_REQUEST['disabled_to_bottom'] === 'true') {
    if (in_array($sort, ["payer_user_id", "category_id", "payment_method_id"], true)) {
        $orderByClauses[] = "$sort $order";
        $orderByClauses[] = "inactive ASC";
    } else {
        $orderByClauses[] = "inactive ASC";
        $orderByClauses[] = "$sort $order";
    }
} else {
    $orderByClauses[] = "$sort $order";
    if ($sort !== "inactive") {
        $orderByClauses[] = "inactive ASC";
    }
}
if ($sort !== "next_payment") {
    $orderByClauses[] = "next_payment ASC";
}
$sql .= " ORDER BY " . implode(", ", $orderByClauses);

$stmt = $db->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, SQLITE3_INTEGER);
}
$res = $stmt->execute();
$incomes = [];
while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
    $incomes[] = $row;
}

$payersByIncome = getPayersByIncome($db, $incomes);
$categoriesByIncome = getCategoriesByIncome($db, $incomes);
$incomesToReturn = [];

foreach ($incomes as $income) {
    $item = $income;
    if (isset($_REQUEST['convert_currency']) && $_REQUEST['convert_currency'] === 'true' && $canConvertCurrency && $income['currency_id'] != $userCurrencyId) {
        $item['price'] = wallos_convert_price($income['price'], $income['currency_id'], $db, $userId);
    }
    $catIds = $categoriesByIncome[$income['id']] ?? [];
    $item['category_ids'] = $catIds;
    $item['category_names'] = array_map(fn($cid) => $categories[$cid] ?? 'No category', $catIds);
    $item['category_name'] = $categories[$income['category_id']] ?? 'No category';

    $payerIds = $payersByIncome[$income['id']] ?? [];
    $item['payer_user_ids'] = $payerIds;
    $item['payer_user_names'] = array_map(fn($pid) => $members[$pid] ?? 'Unknown member', $payerIds);
    $item['payer_user_name'] = $members[$income['payer_user_id']] ?? 'Unknown member';
    $item['payment_method_name'] = $paymentMethods[$income['payment_method_id']] ?? 'Unknown payment method';
    $item['received'] = isIncomeReceived($income['paid_at'] ?? null, $income['cycle'], $income['frequency'], $income['next_payment'], $income['auto_renew'] ?? 1) ? 1 : 0;
    $incomesToReturn[] = $item;
}

echo json_encode([
    "success" => true,
    "title" => "incomes",
    "incomes" => $incomesToReturn,
    "notes" => []
]);
$db->close();
