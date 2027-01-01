<?php

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/dashboard_widget_layout.php';

header('Content-Type: application/json; charset=UTF-8');

$data = json_decode(file_get_contents('php://input'));
$layout = parse_dashboard_widget_layout($data->widgets ?? null);
if ($layout === null) {
    http_response_code(400);
    die(json_encode([
        'success' => false,
        'message' => translate('dashboard_widget_save_failed', $i18n),
    ]));
}

$stmt = $db->prepare('UPDATE settings SET dashboard_widget_layout = :layout WHERE user_id = :userId');
if ($stmt !== false) {
    $stmt->bindValue(':layout', json_encode($layout), SQLITE3_TEXT);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    if ($stmt->execute() && $db->changes() > 0) {
        die(json_encode(['success' => true]));
    }
}

http_response_code(500);
die(json_encode([
    'success' => false,
    'message' => translate('dashboard_widget_save_failed', $i18n),
]));
