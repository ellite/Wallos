<?php

/*
  Shared by the administrator's API endpoints that change something or act:
  POST only, with the API key of the first account.
*/

require_once __DIR__ . '/connect_endpoint.php';
require_once __DIR__ . '/demo_mode.php';
require_once __DIR__ . '/api_helpers.php';
wallos_api_refuse_in_demo_mode();

header('Content-Type: application/json; charset=UTF-8');

function wallos_api_admin_fail($title, $message)
{
    die(json_encode(['success' => false, 'title' => $title, 'message' => $message]));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    wallos_api_admin_fail('Invalid request method', 'Only POST requests are allowed.');
}

$stmt = $db->prepare('SELECT * FROM user WHERE api_key = :apiKey');
$stmt->bindValue(':apiKey', (string) (wallos_api_key_from_headers() ?? $_POST['api_key'] ?? $_POST['apiKey'] ?? ''), SQLITE3_TEXT);
$adminUser = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

if (!$adminUser || $adminUser['id'] !== 1) {
    wallos_api_admin_fail('Forbidden', 'Only the admin user (user ID 1) can do this.');
}
