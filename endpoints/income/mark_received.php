<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$incomeId = $data["id"] ?? null;
if (!$incomeId) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

// Supports both recurring (1..4) and one-time (5) income items
$query = "SELECT * FROM incomes WHERE id = :id AND user_id = :user_id";
$stmt = $db->prepare($query);
$stmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$stmt->bindValue(':user_id', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$income = $result->fetchArray(SQLITE3_ASSOC);

if ($income === false) {
    die(json_encode([
        "success" => false,
        "message" => translate("error", $i18n)
    ]));
}

$currentDate = (new DateTime())->format('Y-m-d');

$updateQuery = "UPDATE incomes SET paid_at = :paidAt WHERE id = :id AND user_id = :userId";
$updateStmt = $db->prepare($updateQuery);
$updateStmt->bindValue(':paidAt', $currentDate, SQLITE3_TEXT);
$updateStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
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
