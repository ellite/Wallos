<?php
// Shared request handling for API endpoints.

function wallos_api_respond($success, $title, $extra = [])
{
    echo json_encode(['success' => $success, 'title' => $title] + $extra);
    exit;
}

/** Returns the id of the user the API key belongs to, or ends the request. */
function wallos_api_user_id($db, $params)
{
    $apiKey = $params['api_key'] ?? $params['apiKey'] ?? null;
    if (!is_string($apiKey) || $apiKey === '') {
        wallos_api_respond(false, 'Missing API key', ['message' => 'API key is required.']);
    }

    $stmt = $db->prepare('SELECT id FROM user WHERE api_key = :apiKey');
    $stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$user) {
        wallos_api_respond(false, 'Unauthorized', ['message' => 'Invalid API key.']);
    }

    return $user['id'];
}

function wallos_api_require_post()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wallos_api_respond(false, 'Invalid request method', ['message' => 'Only POST requests are allowed.']);
    }
}
