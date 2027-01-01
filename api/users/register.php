<?php
/*
This API Endpoint accepts POST requests with a JSON or form body and takes no API
key: it is the registration page, for a client that cannot show it. It follows
the same rules: the first account of a server can always be made, later ones
only while registrations are open and the user limit is not reached.

- username, email, password, confirm_password, main_currency (a code such as
  "USD"): required. firstname, lastname, language: optional.

Returns on success: require_validation (bool), true when the email address has
to be confirmed before signing in.
Returns on refusal: message, and "code", one of registration_closed,
password_login_disabled, missing_fields, invalid_email, invalid_currency,
password_mismatch, username_exists, email_exists, registration_failed.
*/

ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/oidc_settings.php';
require_once '../../includes/register_user.php';

// No cookie goes in or out: this request must not become a web session.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function wallos_register_refuse($code, $message)
{
    wallos_api_respond(false, 'Registration refused', ['code' => $code, 'message' => $message]);
}

wallos_api_require_post();

$body = json_decode((string) file_get_contents('php://input'), true);
$params = is_array($body) ? $body : $_POST;
foreach (['username', 'firstname', 'lastname', 'email', 'password', 'confirm_password', 'main_currency', 'language'] as $name) {
    if (isset($params[$name]) && !is_string($params[$name])) {
        wallos_register_refuse('missing_fields', 'Every field is text.');
    }
}

// As the login page: where only single sign-on is allowed, there is no registration.
$oidc = wallos_get_effective_oidc_configuration($db);
if ($oidc['enabled'] == 1 && $oidc['is_configured'] && (int) $oidc['settings']['password_login_disabled'] === 1) {
    wallos_register_refuse('password_login_disabled', 'This server only allows single sign-on.');
}

if (!wallos_registration_is_open($db)) {
    wallos_register_refuse('registration_closed', 'Registration is closed on this server.');
}

foreach (['username', 'email', 'password', 'confirm_password', 'main_currency'] as $name) {
    if (trim((string) ($params[$name] ?? '')) === '') {
        wallos_register_refuse('missing_fields', 'Send "' . $name . '".');
    }
}
if (!filter_var(trim($params['email']), FILTER_VALIDATE_EMAIL)) {
    wallos_register_refuse('invalid_email', 'The email address is not valid.');
}

require_once '../../includes/i18n/languages.php';
$language = (string) ($params['language'] ?? 'en');
$params['language'] = isset($languages[$language]) ? $language : 'en';

$result = wallos_register_user($db, $params);
if ($result['errors']) {
    $messages = [
        'password_mismatch' => 'The passwords do not match.',
        'username_exists' => 'This username is taken.',
        'email_exists' => 'This email address is already registered.',
        'invalid_currency' => 'Unknown currency.',
        'registration_failed' => 'Registration failed.',
    ];
    $code = $result['errors'][0];
    wallos_register_refuse($code, $messages[$code] ?? 'Registration failed.');
}

wallos_api_respond(true, 'Registered', ['require_validation' => $result['require_validation']]);
