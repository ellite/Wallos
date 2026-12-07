<?php
/*
This API Endpoint accepts GET and POST requests and takes no API key. It tells a
client how one can sign in here, which the login page shows to anyone as well.

Returns: password_login (bool), and sso_name: the single sign-on provider's name,
or null without one.
*/

ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/oidc_settings.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
header('Content-Type: application/json; charset=UTF-8');

$oidc = wallos_get_effective_oidc_configuration($db);
$sso = $oidc['enabled'] == 1 && $oidc['is_configured'];

wallos_api_respond(true, 'Login options', [
    'password_login' => !($sso && (int) $oidc['settings']['password_login_disabled'] === 1),
    'sso_name' => $sso ? (string) ($oidc['settings']['name'] ?? '') : null,
]);
