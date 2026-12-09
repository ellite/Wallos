<?php
/*
Parameters:
- api_key: the API key of the user (required).

Returns: success, title, providers (id, type, model, url, enabled, run_schedule, selected,
last_successful_run, and api_key masked) and recommendations.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';

header('Content-Type: application/json; charset=UTF-8');

$userId = (int) wallos_api_user_id($db, $_REQUEST);

$rows = function ($sql) use ($db, $userId) {
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $list = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        unset($row['user_id']);
        $list[] = $row;
    }

    return $list;
};

$providers = $rows('SELECT * FROM ai_settings WHERE user_id = :userId ORDER BY id');
foreach ($providers as &$provider) {
    if (!empty($provider['api_key'])) {
        $provider['api_key'] = '********';
    }
}
unset($provider);

wallos_api_respond(true, 'ai', [
    'providers' => $providers,
    'recommendations' => $rows('SELECT * FROM ai_recommendations WHERE user_id = :userId ORDER BY id'),
]);
