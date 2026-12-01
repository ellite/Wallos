<?php
require_once __DIR__ . "/../../includes/inputvalidation.php";
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/budget_period_calculations.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "title" => "Invalid request method"]);
    exit;
}

$apiKey = $_REQUEST['api_key'] ?? $_REQUEST['apiKey'] ?? null;
if (!$apiKey || !isset($_REQUEST['month']) || !isset($_REQUEST['year'])) {
    echo json_encode(["success" => false, "title" => "Missing parameters"]);
    exit;
}

$month = (int) $_REQUEST['month'];
$year = (int) $_REQUEST['year'];
if ($month < 1 || $month > 12 || $year < 1970 || $year > 2100) {
    echo json_encode(["success" => false, "title" => "Invalid parameters"]);
    exit;
}

$stmt = $db->prepare("SELECT * FROM user WHERE api_key = :apiKey");
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if (!$user) {
    echo json_encode(["success" => false, "title" => "Invalid API key", "notes" => ["User not found or API key invalid."]]);
    exit;
}

$userId = (int) $user['id'];
$userCurrencyId = (int) $user['main_currency'];

$currStmt = $db->prepare("SELECT * FROM currencies WHERE id = :currencyId");
$currStmt->bindValue(':currencyId', $userCurrencyId, SQLITE3_INTEGER);
$currency = $currStmt->execute()->fetchArray(SQLITE3_ASSOC);
$currencyCode = $currency['code'] ?? 'USD';
$currencySymbol = $currency['symbol'] ?? '$';

$rangeStart = new DateTime(sprintf('%04d-%02d-01', $year, $month));
$rangeEnd = (clone $rangeStart)->modify('last day of this month');
$title = $rangeStart->format('F Y');

$calcTotal = function ($tableName) use ($db, $userId, $rangeStart, $rangeEnd) {
    $total = 0.0;
    $stmt = $db->prepare("SELECT * FROM {$tableName} WHERE user_id = :userId AND inactive = 0");
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $res = $stmt->execute();
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $occ = getSubscriptionOccurrencesInRange($row, $rangeStart, $rangeEnd);
        if (!empty($occ)) {
            $price = wallos_convert_price($row['price'], $row['currency_id'], $db, $userId);
            $total += $price * count($occ);
        }
    }
    return $total;
};

$monthlyIncome = $calcTotal('incomes');
$monthlyCost = $calcTotal('subscriptions');
$netBalance = $monthlyIncome - $monthlyCost;

$formatter = new NumberFormatter('en_US', NumberFormatter::CURRENCY);
echo json_encode([
    'success' => true,
    'title' => $title,
    'monthly_income' => number_format($monthlyIncome, 2, '.', ''),
    'monthly_cost' => number_format($monthlyCost, 2, '.', ''),
    'net_monthly_balance' => number_format($netBalance, 2, '.', ''),
    'localized_monthly_income' => '+' . $formatter->formatCurrency($monthlyIncome, $currencyCode),
    'localized_net_balance' => ($netBalance >= 0 ? '+' : '-') . $formatter->formatCurrency(abs($netBalance), $currencyCode),
    'currency_code' => $currencyCode,
    'currency_symbol' => $currencySymbol,
    'notes' => []
], JSON_UNESCAPED_UNICODE);
$db->close();
