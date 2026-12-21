<?php
require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint.php';
require_once '../../includes/user_data_transfer.php';

header('Content-Type: application/json; charset=UTF-8');

if (getenv('DEMO_MODE')) {
    http_response_code(403);
    die(json_encode(['success' => false, 'message' => 'Not available on Demo Mode']));
}

echo json_encode(['success' => true, 'data' => wallos_export_user_data($db, $userId, '../../images/uploads/logos/')]);
