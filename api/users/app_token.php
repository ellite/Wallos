<?php
/*
This API Endpoint accepts POST requests with a JSON or form body, and takes no
API key: it completes a browser sign-in started at app_login.php.

- code: the one-time code the browser was sent back with.
- verifier: the secret whose SHA-256, base64url encoded, was given as "challenge".

Returns on success: api_key and username.
Returns on refusal: message, and "code" set to invalid_code.
*/

ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/app_sign_in.php';

// No cookie goes in or out: this request must not become a web session.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

wallos_api_require_post();

$body = json_decode((string) file_get_contents('php://input'), true);
$params = is_array($body) ? $body : $_POST;
$code = $params['code'] ?? null;
$verifier = $params['verifier'] ?? null;

$userId = is_string($code) && $code !== '' && is_string($verifier) && $verifier !== ''
    ? wallos_app_sign_in_redeem($db, $code, $verifier)
    : null;
$user = null;
if ($userId !== null) {
    $stmt = $db->prepare('SELECT username, api_key FROM user WHERE id = :userId');
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC) ?: null;
}
if (!$user) {
    wallos_api_respond(false, 'Sign-in expired', ['code' => 'invalid_code', 'message' => 'The sign-in expired or was already used. Try again.']);
}

$apiKey = (string) $user['api_key'];
if ($apiKey === '') {
    $apiKey = bin2hex(random_bytes(32));
    $stmt = $db->prepare('UPDATE user SET api_key = :apiKey WHERE id = :userId');
    $stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->execute();
}

wallos_api_respond(true, 'Signed in', ['api_key' => $apiKey, 'username' => $user['username']]);
