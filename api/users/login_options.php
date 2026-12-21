<?php
/*
This API Endpoint accepts GET and POST requests and takes no API key. It tells a
client how one can sign in here, which the login page shows to anyone as well.

Returns: password_login (bool), sso_name: the single sign-on provider's name, or
null without one, and whether the login page offers registration and
password_reset (bools). no_users is true on a server nobody has registered on
yet: the login page then sends everyone to registration.
*/

ini_set('display_errors', '0');

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/oidc_settings.php';
require_once '../../includes/instance_config.php';
require_once '../../includes/registration_offer.php';

if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
header_remove('Set-Cookie');
header('Content-Type: application/json; charset=UTF-8');

$oidc = wallos_get_effective_oidc_configuration($db);
$sso = $oidc['enabled'] == 1 && $oidc['is_configured'];

$passwordLogin = !($sso && (int) $oidc['settings']['password_login_disabled'] === 1);
$admin = wallos_get_admin_settings($db);
$maxUsers = (int) ($admin['max_users'] ?? 0);
// As login.php decides which of its links to show.
$userCount = (int) $db->querySingle('SELECT COUNT(id) FROM user');

wallos_api_respond(true, 'Login options', [
    'password_login' => $passwordLogin,
    'sso_name' => $sso ? (string) ($oidc['settings']['name'] ?? '') : null,
    'registration' => wallos_registration_offered($passwordLogin, (int) ($admin['registrations_open'] ?? 0) === 1, $userCount, $maxUsers),
    'no_users' => $userCount === 0,
    'password_reset' => $passwordLogin && !empty($admin['smtp_address']) && !empty($admin['server_url']),
]);
