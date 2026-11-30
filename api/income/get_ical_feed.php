<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/currency_rates.php';
require_once '../../includes/ical_helper.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';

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

$userId = (int) $user['id'];
$userCurrencyId = (int) $user['main_currency'];

$stmt = $db->prepare("SELECT * FROM last_exchange_update WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$lastExchangeUpdate = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
$canConvertCurrency = !empty($lastExchangeUpdate['date']);

$currencies = [];
$stmt = $db->prepare("SELECT * FROM currencies WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
while ($c = $res->fetchArray(SQLITE3_ASSOC)) {
    $currencies[$c['id']] = $c;
}

$categories = [];
$stmt = $db->prepare("SELECT * FROM categories WHERE user_id = :userId");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
while ($cat = $res->fetchArray(SQLITE3_ASSOC)) {
    $categories[$cat['id']] = $cat['name'];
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

$notifStmt = $db->prepare("SELECT days FROM notification_settings WHERE user_id = :userId");
$notifStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$notifRow = $notifStmt->execute()->fetchArray(SQLITE3_ASSOC);
$globalNotificationDays = $notifRow['days'] ?? 1;

$stmt = $db->prepare("SELECT * FROM incomes WHERE user_id = :userId AND inactive = 0 ORDER BY next_payment ASC");
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$res = $stmt->execute();
$incomes = [];
while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
    $incomes[] = $row;
}

$payersByIncome = getPayersByIncome($db, $incomes);
$categoriesByIncome = getCategoriesByIncome($db, $incomes);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="income.ics"');

$icsContent = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Wallos//iCalendar//EN\nNAME:Wallos Income\nX-WR-CALNAME:Wallos Income\n";

foreach ($incomes as $income) {
    $wasConverted = isset($_REQUEST['convert_currency']) && $_REQUEST['convert_currency'] === 'true' && $canConvertCurrency && $income['currency_id'] != $userCurrencyId;
    if ($wasConverted) {
        $income['price'] = wallos_convert_price($income['price'], $income['currency_id'], $db, $userId);
        $income['currency_id'] = $userCurrencyId;
    }

    $catLabel = payerNamesLabel($categoriesByIncome[$income['id']] ?? [], $categories) ?: 'No category';
    $payerLabel = payerNamesLabel($payersByIncome[$income['id']] ?? [], $members) ?: 'Unknown member';
    $pmLabel = $paymentMethods[$income['payment_method_id']] ?? 'Unknown payment method';
    $currSymbol = $currencies[$income['currency_id']]['symbol'] ?? '';
    $trigger = ($income['notify_days_before'] == -1) ? $globalNotificationDays : ($income['notify_days_before'] ?: 1);
    $priceStr = number_format($income['price'], 2);

    $uid = 'wallos-income-' . $income['id'] . '@wallos';
    $summary = icalEscape('[+] ' . html_entity_decode($income['name'], ENT_QUOTES, 'UTF-8'));
    $notes = icalEscape($income['notes']);
    $category = icalEscape($catLabel);
    $paymentMethod = icalEscape($pmLabel);
    $payer = icalEscape($payerLabel);
    $description = "Amount: +{$currSymbol}{$priceStr}\\nCategory: {$category}\\nPayout Method: {$paymentMethod}\\nRecipient: {$payer}\\nNotes: {$notes}";
    $dtstamp = gmdate('Ymd\THis\Z');
    $dtstart = (new DateTime($income['next_payment']))->format('Ymd');
    $dtend = (new DateTime($income['next_payment']))->format('Ymd');
    $location = icalEscape($income['url'] ?? '');
    $alarm_trigger = '-P' . $trigger . 'D';

    $summaryLine = icalFold('SUMMARY:' . $summary);
    $descriptionLine = icalFold('DESCRIPTION:' . $description);
    $locationLine = icalFold('LOCATION:' . $location);

    $icsContent .= <<<ICS
BEGIN:VEVENT
UID:$uid
DTSTAMP:$dtstamp
$summaryLine
$descriptionLine
DTSTART;VALUE=DATE:$dtstart
DTEND;VALUE=DATE:$dtend
$locationLine
STATUS:CONFIRMED
TRANSP:OPAQUE
BEGIN:VALARM
ACTION:DISPLAY
DESCRIPTION:Reminder
TRIGGER:$alarm_trigger
END:VALARM
END:VEVENT

ICS;
}

$icsContent .= "END:VCALENDAR\n";
echo $icsContent;
$db->close();
