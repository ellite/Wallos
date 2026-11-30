<?php
require_once '../../includes/connect_endpoint.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'title' => 'Invalid request method', 'message' => 'Only POST requests are allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonData = json_decode($rawBody, true);
$payload = is_array($jsonData) ? $jsonData : $_POST;

$apiKey = $payload['api_key'] ?? $payload['apiKey'] ?? null;
$incomeId = $payload['id'] ?? $payload['income_id'] ?? $payload['incomeId'] ?? null;
$markReceived = isset($payload['received']) ? (bool) intval($payload['received']) : true;

if (!$apiKey || !$incomeId) {
    echo json_encode(['success' => false, 'title' => 'Missing parameters', 'message' => 'Both API key and income ID are required.']);
    exit;
}

$incomeId = intval($incomeId);
$stmt = $db->prepare("SELECT * FROM user WHERE api_key = :apiKey");
$stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

if (!$user) {
    echo json_encode(['success' => false, 'title' => 'Unauthorized', 'message' => 'Invalid API key.']);
    exit;
}

$userId = (int) $user['id'];
$incStmt = $db->prepare("SELECT * FROM incomes WHERE id = :id AND user_id = :userId");
$incStmt->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$incStmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$income = $incStmt->execute()->fetchArray(SQLITE3_ASSOC);

if (!$income) {
    echo json_encode(['success' => false, 'title' => 'Income not found', 'message' => 'Income not found or does not belong to you.']);
    exit;
}

if ($markReceived) {
    $currentDate = (new DateTime())->format('Y-m-d');
    $upd = $db->prepare("UPDATE incomes SET paid_at = :paidAt WHERE id = :id AND user_id = :userId");
    $upd->bindValue(':paidAt', $currentDate, SQLITE3_TEXT);
} else {
    if ((int) $income['cycle'] === 5 && (int) $income['auto_renew'] === 1) {
        $upd = $db->prepare("UPDATE incomes SET paid_at = NULL, auto_renew = 0 WHERE id = :id AND user_id = :userId");
    } else {
        $upd = $db->prepare("UPDATE incomes SET paid_at = NULL WHERE id = :id AND user_id = :userId");
    }
}
$upd->bindValue(':id', $incomeId, SQLITE3_INTEGER);
$upd->bindValue(':userId', $userId, SQLITE3_INTEGER);

if ($upd->execute()) {
    echo json_encode([
        'success' => true,
        'title' => $markReceived ? 'Income marked as received' : 'Income unmarked',
        'message' => $markReceived ? 'Income marked as received.' : 'Income marked as pending.'
    ]);
} else {
    echo json_encode(['success' => false, 'title' => 'Database error', 'message' => $db->lastErrorMsg()]);
}
$db->close();
