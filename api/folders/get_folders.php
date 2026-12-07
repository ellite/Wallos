<?php
/*
Parameters:
- api_key: the API key of the user (required).

Returns: success, title and folders (id, name, color, order, count), in display order.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

$userId = wallos_api_user_id($db, $_REQUEST);

$stmt = $db->prepare('SELECT f.id, f.name, f.color, f."order", COUNT(s.id) AS count
    FROM folders f
    LEFT JOIN subscriptions s ON s.folder_id = f.id AND s.user_id = f.user_id
    WHERE f.user_id = :userId
    GROUP BY f.id
    ORDER BY f."order" ASC');
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$result = $stmt->execute();

$folders = [];
while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
    $folders[] = $row;
}

wallos_api_respond(true, 'folders', ['folders' => $folders]);
