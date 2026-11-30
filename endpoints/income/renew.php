<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once __DIR__ . '/../../includes/payment_schedule.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$currentDate = new DateTime();
$incomeId = $data["id"] ?? null;

$query = "SELECT * FROM incomes WHERE id = :id AND user_id = :user_id AND auto_renew = 0 AND cycle != 5";
$stmt = $db->prepare($query);
$stmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$incomeToRenew = $result->fetchArray(SQLITE3_ASSOC);
if ($incomeToRenew === false) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

try {
    $nextPaymentDate = wallos_advance_payment($incomeToRenew['next_payment'], $incomeToRenew['frequency'], $incomeToRenew['cycle'], $currentDate, true);
} catch (Throwable $e) {
    http_response_code(400);
    die(json_encode(['success' => false, 'message' => 'Invalid income schedule.']));
}

$updateQuery = "UPDATE incomes SET next_payment = :nextPaymentDate WHERE id = :incomeId AND user_id = :userId";
$updateStmt = $db->prepare($updateQuery);
$updateStmt->bindValue(':nextPaymentDate', $nextPaymentDate->format('Y-m-d'), SQLITE3_TEXT);
$updateStmt->bindValue(':incomeId', $incomeId, SQLITE3_INTEGER);
$updateStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);

if ($updateStmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => translate('success', $i18n),
        "id" => $incomeId
    ]);
} else {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}
