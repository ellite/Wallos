<?php
/*
  Lets an API endpoint run the web endpoint that already does the job, so both
  behave the same way. Include this, then:

      require wallos_bridge_to('notifications/saveemailnotifications.php');

  at the top level of the API file, where the web endpoint expects to run.

  The API key is read from the X-API-Key or Authorization: Bearer header, or
  from "api_key" in the query,
  form or JSON body. Where a web endpoint has its own "api_key" field (a third
  party's key), set $apiKeyOutsideBodyOnly first: otherwise a request without the
  header would authenticate with that field and then pass the Wallos key on to
  the third party.

  The web endpoints read $_SESSION. It is filled for this request only and never
  saved, so a call made with an API key does not leave a signed-in session.
*/

// A notice printed into the body would break the JSON.
ini_set('display_errors', '0');

require_once __DIR__ . '/connect_endpoint.php';
require_once __DIR__ . '/api_helpers.php';
require_once __DIR__ . '/local_password.php';
require_once __DIR__ . '/login_throttle.php';

header('Content-Type: application/json; charset=UTF-8');

$apiBody = json_decode((string) file_get_contents('php://input'), true);
$apiBody = is_array($apiBody) ? $apiBody : [];

// Where the body's "api_key" is a third party's, it does not count as ours
$headerApiKey = wallos_api_key_from_headers(!empty($apiKeyOutsideBodyOnly) ? $_GET : null);
if ($headerApiKey !== null) {
    $apiKeyParams = ['api_key' => $headerApiKey];
} elseif (!empty($apiKeyOutsideBodyOnly)) {
    $apiKeyParams = $_GET;
} else {
    $apiKeyParams = $_GET + $_POST + $apiBody;
}
$userId = (int) wallos_api_user_id($db, $apiKeyParams);

// The read endpoints mask stored secrets. Saving the mask would silently
// destroy them, and filling them back in would let a key holder send them to a
// server of their choosing, so they have to be entered again.
$apiValues = [$apiBody, $_POST];
array_walk_recursive($apiValues, function ($value) {
    if ($value === '********') {
        wallos_api_respond(false, 'Masked value', ['message' => 'Send the real value in place of "********".']);
    }
});

if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
$_SESSION = [
    'loggedin' => true,
    'userId' => $userId,
    'username' => $db->querySingle('SELECT username FROM user WHERE id = ' . $userId),
];
define('WALLOS_API_BRIDGE', true);

/** Moves to a web endpoint's directory and returns its file name, ready to require. */
function wallos_bridge_to($endpoint)
{
    chdir(__DIR__ . '/../endpoints/' . dirname($endpoint));

    return basename($endpoint);
}

/**
 * For actions a leaked API key must not be enough for: ends the request unless
 * "current_password" is right. Failures count towards the login throttle.
 */
function wallos_bridge_require_password($db, $userId, array $params)
{
    $username = $_SESSION['username'];
    $ip = wallos_login_client_ip();
    if (wallos_login_is_throttled($db, $username, $ip)) {
        wallos_api_respond(false, 'Too many attempts', ['message' => 'Too many failed attempts. Try again later.']);
    }

    $user = $db->querySingle('SELECT password, local_password_set FROM user WHERE id = ' . (int) $userId, true);
    $password = $params['current_password'] ?? '';
    $error = wallos_profile_password_error($user, is_string($password) ? $password : '');
    if ($error === 'oidc_password_managed') {
        wallos_api_respond(false, 'No local password', ['message' => 'This account signs in with OIDC. Use the web interface.']);
    }
    if ($error !== null) {
        wallos_login_record_failure($db, $username, $ip);
        wallos_api_respond(false, 'Password required', ['message' => 'Your current password is missing or not correct.']);
    }
    wallos_login_clear_failures($db, $username, $ip);
}

/** Picks the web endpoint for a request parameter, or ends the request. */
function wallos_bridge_choice($value, array $choices, $name)
{
    if (!is_string($value) || !isset($choices[$value])) {
        wallos_api_respond(false, 'Invalid parameter', [
            'message' => "Parameter \"$name\" must be one of: " . implode(', ', array_keys($choices)) . '.',
        ]);
    }

    return $choices[$value];
}
