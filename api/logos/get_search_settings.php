<?php
/*
Returns: google_configured, whether a SerpAPI key is stored so that search_logos.php
can be asked for source=google. The key itself is not returned.
*/

require_once '../../includes/api_bridge.php';

$stmt = $db->prepare('SELECT COUNT(*) FROM google_search WHERE user_id = :userId');
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
$row = $stmt->execute()->fetchArray(SQLITE3_NUM);

echo json_encode(['success' => true, 'google_configured' => $row[0] > 0]);
