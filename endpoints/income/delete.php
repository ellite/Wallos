<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/logo_cleanup.php';

$postData = file_get_contents("php://input");
$data = json_decode($postData, true);

$incomeId = $data["id"] ?? null;

$logoStmt = $db->prepare("SELECT logo, logo_variant FROM incomes WHERE id = :incomeId AND user_id = :userId");
$logoStmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
$logoStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$logoResult = $logoStmt->execute();
$logoRow = $logoResult ? $logoResult->fetchArray(SQLITE3_ASSOC) : false;

$payersStmt = $db->prepare("DELETE FROM income_payers WHERE income_id IN (SELECT id FROM incomes WHERE id = :incomeId AND user_id = :userId)");
$payersStmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
$payersStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$payersStmt->execute();

$categoriesStmt = $db->prepare("DELETE FROM income_categories WHERE income_id IN (SELECT id FROM incomes WHERE id = :incomeId AND user_id = :userId)");
$categoriesStmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
$categoriesStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
$categoriesStmt->execute();

$deleteQuery = "DELETE FROM incomes WHERE id = :incomeId AND user_id = :userId";
$deleteStmt = $db->prepare($deleteQuery);
$deleteStmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
$deleteStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);

if ($deleteStmt->execute()) {
    $query = "UPDATE incomes SET replacement_income_id = NULL WHERE replacement_income_id = :incomeId AND user_id = :userId";
    $stmt = $db->prepare($query);
    $stmt->bindParam(':incomeId', $incomeId, SQLITE3_INTEGER);
    $stmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
    $stmt->execute();

    if ($logoRow !== false) {
        deleteLogoFileIfUnused($db, $logoRow['logo'], '../../images/uploads/logos/');
        deleteLogoFileIfUnused($db, $logoRow['logo_variant'], '../../images/uploads/logos/');
    }

    echo json_encode([
        "success" => true,
        "message" => translate('income_deleted', $i18n)
    ]);
} else {
    echo json_encode([
        "success" => false,
        "message" => translate('error_deleting_income', $i18n)
    ]);
}
$db->close();
