<?php
/*
This API Endpoint accepts POST requests with a JSON or form body, and is the one
endpoint that takes no API key: it signs in with the account's password and
returns the key, so that a client does not have to ask the user to copy it.

- username, password: required.
- totp_code: for accounts with two-factor authentication; a backup code works too.

Returns on success: api_key and username.
Returns on refusal: message, and "code", one of missing_credentials,
password_login_disabled, too_many_attempts, invalid_login, email_not_verified,
totp_required, invalid_totp.
*/

ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/login_throttle.php';
require_once '../../includes/oidc_settings.php';
require_once '../../includes/totp_verify.php';

// No cookie goes in or out: this request must not become a web session.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function wallos_login_refuse($code, $title, $message)
{
    wallos_api_respond(false, $title, ['code' => $code, 'message' => $message]);
}

// A password has no business in an address, where it would be logged.
wallos_api_require_post();

$body = json_decode((string) file_get_contents('php://input'), true);
$params = is_array($body) ? $body : $_POST;

$username = $params['username'] ?? null;
$password = $params['password'] ?? null;
$totpCode = $params['totp_code'] ?? '';
if (!is_string($username) || $username === '' || !is_string($password) || $password === '' || !is_string($totpCode)) {
    wallos_login_refuse('missing_credentials', 'Missing credentials', 'Send "username" and "password".');
}

$oidc = wallos_get_effective_oidc_configuration($db);
if ($oidc['enabled'] == 1 && $oidc['is_configured'] && (int) $oidc['settings']['password_login_disabled'] === 1) {
    wallos_login_refuse('password_login_disabled', 'Password login disabled', 'This server only allows single sign-on. Use an API key.');
}

$ip = wallos_login_client_ip();
if (wallos_login_is_throttled($db, $username, $ip)) {
    wallos_login_refuse('too_many_attempts', 'Too many attempts', 'Too many failed attempts. Try again later.');
}

$stmt = $db->prepare('SELECT id, username, password, api_key, totp_enabled FROM user WHERE username = :username');
$stmt->bindValue(':username', $username, SQLITE3_TEXT);
$user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
if (!$user || !password_verify($password, $user['password'])) {
    wallos_login_record_failure($db, $username, $ip);
    wallos_login_refuse('invalid_login', 'Login failed', 'Wrong username or password.');
}

$stmt = $db->prepare('SELECT 1 FROM email_verification WHERE user_id = :userId');
$stmt->bindValue(':userId', $user['id'], SQLITE3_INTEGER);
if ($stmt->execute()->fetchArray(SQLITE3_ASSOC)) {
    wallos_login_refuse('email_not_verified', 'Email not verified', 'Confirm your email address before signing in.');
}

if ((int) $user['totp_enabled'] === 1) {
    $totpCode = trim($totpCode);
    if ($totpCode === '') {
        wallos_login_refuse('totp_required', 'Two-factor code required', 'Send the code from your authenticator app as "totp_code".');
    }
    $check = wallos_totp_check($db, $user['id'], $totpCode);
    if (!$check['valid']) {
        // Counted as a failed login too, so codes cannot be guessed at the pace the lockout allows.
        wallos_login_record_failure($db, $username, $ip);
        wallos_login_refuse('invalid_totp', 'Wrong code', $check['locked']
            ? 'Too many wrong codes. Wait a moment and try again.'
            : 'The two-factor code is wrong or already used.');
    }
}

wallos_login_clear_failures($db, $username, $ip);

$apiKey = (string) $user['api_key'];
if ($apiKey === '') {
    $apiKey = bin2hex(random_bytes(32));
    $stmt = $db->prepare('UPDATE user SET api_key = :apiKey WHERE id = :userId');
    $stmt->bindValue(':apiKey', $apiKey, SQLITE3_TEXT);
    $stmt->bindValue(':userId', $user['id'], SQLITE3_INTEGER);
    $stmt->execute();
}

wallos_api_respond(true, 'Signed in', ['api_key' => $apiKey, 'username' => $user['username']]);
