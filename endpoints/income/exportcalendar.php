<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/getdbkeys.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';
require_once '../../includes/ical_helper.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$id = $data['id'] ?? null;

$stmt = $db->prepare('SELECT * FROM incomes WHERE id = :id AND user_id = :userId');
$stmt->bindParam(':id', $id, SQLITE3_INTEGER);
$stmt->bindParam(':userId', $_SESSION['userId'], SQLITE3_INTEGER);
$result = $stmt->execute();

if ($result === false) {
    die(json_encode([
        'success' => false,
        'message' => "Income not found"
    ]));
}

$income = $result->fetchArray(SQLITE3_ASSOC);

if ($income) {
    $income['payer_user'] = payerNamesLabel(getPayersByIncome($db, [$income])[$income['id']] ?? [], array_map(fn($m) => $m['name'] ?? '', $members));
    $income['category'] = payerNamesLabel(getCategoriesByIncome($db, [$income])[$income['id']] ?? [], array_map(fn($c) => $c['name'] ?? '', $categories));
    $income['payment_method'] = $payment_methods[$income['payment_method_id']]['name'] ?? '';
    $income['currency'] = $currencies[$income['currency_id']]['symbol'] ?? '';
    $income['trigger'] = ($income['notify_days_before'] && $income['notify_days_before'] > 0) ? $income['notify_days_before'] : 1;
    $income['price'] = number_format($income['price'], 2);

    $uid = 'wallos-income-' . $income['id'] . '@wallos';
    $summary = icalEscape('[+] ' . html_entity_decode($income['name'], ENT_QUOTES, 'UTF-8'));
    $notes = icalEscape($income['notes']);
    $category = icalEscape($income['category']);
    $paymentMethod = icalEscape($income['payment_method']);
    $payer = icalEscape($income['payer_user']);
    $description = "Amount: +{$income['currency']}{$income['price']}\\nCategory: {$category}\\nPayout Method: {$paymentMethod}\\nRecipient: {$payer}\\n\\nNotes: {$notes}";

    $dtstamp = gmdate('Ymd\THis\Z');
    $dtstart = (new DateTime($income['next_payment']))->format('Ymd');
    $dtend = (new DateTime($income['next_payment']))->format('Ymd');
    $location = icalEscape(isset($income['url']) ? $income['url'] : '');
    $alarm_trigger = '-P' . $income['trigger'] . 'D';

    $summaryLine = icalFold('SUMMARY:' . $summary);
    $descriptionLine = icalFold('DESCRIPTION:' . $description);
    $locationLine = icalFold('LOCATION:' . $location);

    $icsContent = <<<ICS
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Wallos//iCalendar//EN
CALSCALE:GREGORIAN
METHOD:PUBLISH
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
END:VCALENDAR
ICS;

    echo json_encode([
        'success' => true,
        'ics' => $icsContent,
        'name' => $income['name']
    ]);
} else {
    echo json_encode([
        'success' => false,
        'message' => "Income not found"
    ]);
}
