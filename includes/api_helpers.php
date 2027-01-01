<?php
// Shared request handling for API endpoints.

function wallos_api_respond($success, $title, $extra = [])
{
    echo json_encode(['success' => $success, 'title' => $title] + $extra);
    exit;
}

/**
 * The API key sent in a header, or null when neither header carries one.
 *
 * X-API-Key wins over Authorization, matching what the bridge endpoints
 * already accepted. A Bearer value with spaces in it is not a key, so it is
 * ignored rather than truncated. Some SAPIs only expose the Authorization
 * header under the REDIRECT_ name.
 */
function wallos_api_key_from_headers()
{
    $headerKey = $_SERVER['HTTP_X_API_KEY'] ?? null;
    if (is_string($headerKey) && trim($headerKey) !== '') {
        return trim($headerKey);
    }

    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if (is_string($authorization) && preg_match('/^Bearer[ \t]+([^ \t]+)$/i', trim($authorization), $matches)) {
        return $matches[1];
    }

    return null;
}

/** Returns the id of the user the API key belongs to, or ends the request. */
function wallos_api_user_id($db, $params)
{
    $apiKey = wallos_api_key_from_headers() ?? $params['api_key'] ?? $params['apiKey'] ?? null;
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
