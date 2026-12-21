<?php
/*
Parameters:
- api_key: the API key of the administrator (required).

Returns: success, title and users (id, username, email).
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

if ((int) wallos_api_user_id($db, $_REQUEST) !== 1) {
    wallos_api_respond(false, 'Unauthorized', ['message' => 'Only the administrator can list users.']);
}

$result = $db->query('SELECT id, username, email FROM user ORDER BY id');
$users = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $users[] = $row;
}

wallos_api_respond(true, 'users', ['users' => $users]);
