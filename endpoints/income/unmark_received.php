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

// If a one-time income had auto-credit enabled and its date has arrived,
// unmarking it also switches auto_renew off so it genuinely stays pending.
if ((int) $income['cycle'] === 5 && (int) $income['auto_renew'] === 1) {
    $updateQuery = "UPDATE incomes SET paid_at = NULL, auto_renew = 0 WHERE id = :id AND user_id = :userId";
} else {
    $updateQuery = "UPDATE incomes SET paid_at = NULL WHERE id = :id AND user_id = :userId";
}

$updateStmt = $db->prepare($updateQuery);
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
