<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/income_payers.php';
require_once '../../includes/income_categories.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$incomeId = $data["id"] ?? null;
$query = "SELECT * FROM incomes WHERE id = :id AND user_id = :user_id";
$stmt = $db->prepare($query);
$stmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$incomeToClone = $result->fetchArray(SQLITE3_ASSOC);
if ($incomeToClone === false) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$incomeToClone['cycle'] = in_array((int) $incomeToClone['cycle'], [1, 2, 3, 4, 5], true) ? (int) $incomeToClone['cycle'] : 3;
$incomeToClone['frequency'] = max(1, min(366, (int) $incomeToClone['frequency']));
if ($incomeToClone['cycle'] === 5) {
    $incomeToClone['frequency'] = 1;
}

$query = "INSERT INTO incomes (name, logo, logo_text_color, logo_variant, price, currency_id, next_payment, auto_renew, start_date, cycle, frequency, notes, payment_method_id, payer_user_id, category_id, folder_id, notify, url, inactive, notify_days_before, user_id, cancellation_date, replacement_income_id) VALUES (:name, :logo, :logo_text_color, :logo_variant, :price, :currency_id, :next_payment, :auto_renew, :start_date, :cycle, :frequency, :notes, :payment_method_id, :payer_user_id, :category_id, :folder_id, :notify, :url, :inactive, :notify_days_before, :user_id, :cancellation_date, :replacement_income_id)";
$cloneStmt = $db->prepare($query);
$cloneStmt->bindValue(':name', $incomeToClone['name'], SQLITE3_TEXT);
$cloneStmt->bindValue(':logo', $incomeToClone['logo'], SQLITE3_TEXT);
$cloneStmt->bindValue(':logo_text_color', $incomeToClone['logo_text_color'], SQLITE3_TEXT);
$cloneStmt->bindValue(':logo_variant', $incomeToClone['logo_variant'], SQLITE3_TEXT);
$cloneStmt->bindValue(':price', $incomeToClone['price'], SQLITE3_FLOAT);
$cloneStmt->bindValue(':currency_id', $incomeToClone['currency_id'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':next_payment', $incomeToClone['next_payment'], SQLITE3_TEXT);
$cloneStmt->bindValue(':auto_renew', $incomeToClone['auto_renew'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':start_date', $incomeToClone['start_date'], SQLITE3_TEXT);
$cloneStmt->bindValue(':cycle', $incomeToClone['cycle'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':frequency', $incomeToClone['frequency'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':notes', $incomeToClone['notes'], SQLITE3_TEXT);
$cloneStmt->bindValue(':payment_method_id', $incomeToClone['payment_method_id'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':payer_user_id', $incomeToClone['payer_user_id'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':category_id', $incomeToClone['category_id'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':folder_id', $incomeToClone['folder_id'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':notify', $incomeToClone['notify'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':url', $incomeToClone['url'], SQLITE3_TEXT);
$cloneStmt->bindValue(':inactive', $incomeToClone['inactive'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':notify_days_before', $incomeToClone['notify_days_before'], SQLITE3_INTEGER);
$cloneStmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$cloneStmt->bindValue(':cancellation_date', $incomeToClone['cancellation_date'], SQLITE3_TEXT);
$cloneStmt->bindValue(':replacement_income_id', $incomeToClone['replacement_income_id'], SQLITE3_INTEGER);

if ($cloneStmt->execute()) {
    $clonedId = $db->lastInsertRowID();
    saveIncomePayers($db, $clonedId, getPayersByIncome($db, [$incomeToClone])[$incomeToClone['id']] ?? []);
    saveIncomeCategories($db, $clonedId, getCategoriesByIncome($db, [$incomeToClone])[$incomeToClone['id']] ?? []);
    echo json_encode([
        "success" => true,
        "message" => translate('success', $i18n),
        "id" => $clonedId
    ]);
} else {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$db->close();
?>
