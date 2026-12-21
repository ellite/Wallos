<?php
/*
  Where the mobile app sends the browser to sign in. See includes/app_sign_in.php.

  GET ?challenge=…&state=…[&sso=1] starts; the person then signs in as usual,
  and is asked to allow the app.
*/
require_once 'includes/connect.php';
require_once 'includes/checkuser.php';
require_once 'includes/oidc_settings.php';
require_once 'includes/remember_me.php';
require_once 'includes/app_sign_in.php';

require_once 'includes/i18n/languages.php';
require_once 'includes/i18n/getlang.php';
require_once 'includes/i18n/' . $lang . '.php';

require_once 'includes/version.php';
require_once 'includes/theme_helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['lifetime' => 30 * 24 * 60 * 60, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
require_once 'libs/csrf.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function wallos_app_sign_in_go($location)
{
    global $db;
    $db->close();
    header('Location: ' . $location, true, 303);
    exit();
}

if ($userCount == 0) {
    wallos_app_sign_in_go('registration.php');
}

if (isset($_GET['challenge'])) {
    if (!wallos_app_sign_in_start($_GET['challenge'], $_GET['state'] ?? null, isset($_GET['sso']))) {
        wallos_app_sign_in_go('.');
    }
}

$pending = wallos_app_sign_in_pending();
if (!$pending) {
    wallos_app_sign_in_go('.');
}

$signedIn = isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true && wallos_session_identity_is_current($db);
if (!$signedIn) {
    if (isset($_SESSION['loggedin'])) {
        wallos_reset_session();
        $_SESSION['app_sign_in'] = $pending;
    }
    $signedIn = restoreSessionFromRememberMeCookie($db) !== false;
}

if (!$signedIn) {
    // Straight to the provider when the app's single sign-on button was used.
    // Only once: after a failure there, the login page explains what happened.
    $oidc = wallos_get_effective_oidc_configuration($db);
    if ($pending['sso'] && $oidc['enabled'] == 1 && $oidc['is_configured']) {
        $_SESSION['app_sign_in']['sso'] = false;
        $_SESSION['oidc_state'] = bin2hex(random_bytes(16));
        wallos_app_sign_in_go(wallos_oidc_authorization_url($oidc['settings'], $_SESSION['oidc_state']));
    }
    wallos_app_sign_in_go('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        wallos_app_sign_in_go('app_login.php');
    }
    unset($_SESSION['app_sign_in']);

    $answer = ['error' => 'cancelled'];
    if (isset($_POST['allow'])) {
        $code = wallos_app_sign_in_issue($db, $_SESSION['userId'], $pending['challenge']);
        $answer = $code === null ? ['error' => 'failed'] : ['code' => $code];
    }
    wallos_app_sign_in_go(WALLOS_APP_SIGN_IN_URL . '?' . http_build_query($answer + ['state' => $pending['state']]));
}

$theme = isset($_COOKIE['theme']) ? sanitize_theme_mode($_COOKIE['theme']) : 'light';
$colorTheme = isset($_COOKIE['colorTheme']) ? sanitize_color_theme($_COOKIE['colorTheme']) : 'blue';
$token = generate_csrf_token();
// Stored escaped, like every username.
$question = str_replace('{name}', $_SESSION['username'], htmlspecialchars(translate('app_sign_in_question', $i18n)));
$db->close();
?>
<!DOCTYPE html>
<html dir="<?= $languages[$lang]['dir'] ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="<?= $theme == "light" ? "#FFFFFF" : "#12151C" ?>">
    <title>Wallos - Subscription Tracker</title>
    <link rel="icon" type="image/png" href="images/icon/favicon.ico" sizes="16x16">
    <link rel="stylesheet" href="styles/theme.css?<?= $version ?>">
    <link rel="stylesheet" href="styles/login.css?<?= $version ?>">
    <?php if ($colorTheme != "blue") { ?>
        <link rel="stylesheet" href="styles/themes/<?= $colorTheme ?>.css?<?= $version ?>">
    <?php } ?>
    <link rel="stylesheet" href="styles/barlow.css">
    <?php if ($theme != "light") { ?>
        <link rel="stylesheet" href="styles/login-dark-theme.css?<?= $version ?>">
    <?php } ?>
</head>

<body class="<?= $languages[$lang]['dir'] ?>">
    <div class="content">
        <section class="container">
            <header>
                <div class="logo-image" title="Wallos - Subscription Tracker">
                    <?php include "images/siteicons/svg/logo.php"; ?>
                </div>
                <p><?= $question ?></p>
            </header>
            <form action="app_login.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
                <p><?= htmlspecialchars(translate('app_sign_in_warning', $i18n)) ?></p>
                <div class="form-group">
                    <input type="submit" name="allow" value="<?= htmlspecialchars(translate('app_sign_in_allow', $i18n)) ?>">
                </div>
                <div class="form-group">
                    <input type="submit" class="secondary-button" name="cancel" value="<?= htmlspecialchars(translate('cancel', $i18n)) ?>">
                </div>
            </form>
        </section>
    </div>
</body>

</html>
