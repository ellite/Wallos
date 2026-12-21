<?php
/*
Parameters:
- api_key: the API key of the user (required).

Returns: success, title, current, builtin and uploaded (image paths relative to the server URL).
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

$userId = (int) wallos_api_user_id($db, $_REQUEST);

$builtin = array_map(fn($path) => 'images/avatars/' . basename($path), glob('../../images/avatars/*.svg') ?: []);
sort($builtin, SORT_NATURAL);

$stmt = $db->prepare('SELECT path FROM uploaded_avatars WHERE user_id = :userId ORDER BY id');
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();
$uploaded = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $uploaded[] = $row['path'];
}

wallos_api_respond(true, 'avatars', [
    'current' => $db->querySingle('SELECT avatar FROM user WHERE id = ' . $userId),
    'builtin' => $builtin,
    'uploaded' => $uploaded,
]);
