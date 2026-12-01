<?php
require_once '../../includes/connect_endpoint.php';

if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    die(json_encode([
        "success" => false,
        "message" => translate('session_expired', $i18n)
    ]));
}

require_once '../../includes/getdbkeys.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/upcoming_incomes.php';

$incomes = [];

$query = "SELECT * FROM incomes WHERE user_id = :userId";
$stmt = $db->prepare($query);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();

while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $cycle = $cycles[$row['cycle']]['name'] ?? 'Monthly';
    $frequency = $row['frequency'];

    $cyclesMap = [
        'Daily' => 'Days',
        'Weekly' => 'Weeks',
        'Monthly' => 'Months',
        'Yearly' => 'Years',
    ];

    if ((int) $row['cycle'] === 5 || $frequency == 1) {
        $cyclePrint = $cycle;
    } else {
        $cyclePrint = "Every " . $frequency . " " . ($cyclesMap[$cycle] ?? $cycle);
    }

    $payerIds = getPayersByIncome($db, [$row])[$row['id']] ?? [];
    $categoryIds = getCategoriesByIncome($db, [$row])[$row['id']] ?? [];
    $received = isIncomeReceived($row['paid_at'] ?? null, $row['cycle'], $row['frequency'], $row['next_payment'], $row['auto_renew'] ?? 1);

    $incomes[] = [
        'Name' => str_replace(',', ' ', $row['name']),
        'Cycle' => $cyclePrint,
        'Next Date' => $row['next_payment'],
        'Confirmation' => $row['auto_renew'] ? 'Automatic' : 'Manual',
        'Received' => $received ? 'Yes' : 'No',
        'Category' => str_replace(',', ' ', payerNamesLabel($categoryIds, array_map(fn($c) => $c['name'] ?? '', $categories), ' / ')),
        'Payout Method' => str_replace(',', ' ', $payment_methods[$row['payment_method_id'] ?? '']['name'] ?? ''),
        'Recipient' => str_replace(',', ' ', payerNamesLabel($payerIds, array_map(fn($m) => $m['name'] ?? '', $members), ' / ')),
        'Amount' => '+' . ($currencies[$row['currency_id'] ?? '']['symbol'] ?? '') . $row['price'],
        'Notes' => str_replace(',', ' ', $row['notes'] ?? ''),
        'URL' => $row['url'],
        'State' => $row['inactive'] ? 'Disabled' : 'Enabled',
        'Notifications' => $row['notify'] ? 'Enabled' : 'Disabled',
        'End Date' => $row['cancellation_date'],
        'Active' => $row['inactive'] ? 'No' : 'Yes',
    ];
}

die(json_encode([
    "success" => true,
    "incomes" => $incomes
]));
?>
