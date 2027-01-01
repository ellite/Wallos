<?php
require_once 'includes/connect.php';
require_once 'includes/checkuser.php';
require_once 'includes/oidc_settings.php';
require_once 'includes/login_throttle.php';
require_once 'includes/find_user.php';
require_once 'includes/login_token_hash.php';
require_once 'includes/oidc/pending_link.php';

require_once 'includes/i18n/languages.php';
require_once 'includes/i18n/getlang.php';
require_once 'includes/i18n/' . $lang . '.php';

require_once 'includes/version.php';
require_once 'includes/theme_helpers.php';

if ($userCount == 0) {
    header("Location: registration.php");
    exit();
}

$secondsInMonth = 30 * 24 * 60 * 60;
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => $secondsInMonth,             
        'httponly' => true,          
        'samesite' => 'Lax'          
    ]);
    session_start();
}
if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
    $db->close();
    header("Location: .");
    exit();
}

$demoMode = getenv('DEMO_MODE');

$cookieExpire = time() + (30 * 24 * 60 * 60);

// Check if login is disabled
$adminQuery = "SELECT login_disabled FROM admin";
$adminResult = $db->query($adminQuery);
$adminRow = $adminResult->fetchArray(SQLITE3_ASSOC);
if ($adminRow['login_disabled'] == 1) {

    $query = "SELECT id, username, main_currency, language FROM user WHERE id = :id";
    $stmt = $db->prepare($query);
    $stmt->bindValue(':id', 1, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $row = $result->fetchArray(SQLITE3_ASSOC);

    if ($row === false) {
        // Something is wrong with admin user. Reenable login
        $updateQuery = "UPDATE admin SET login_disabled = 0";
        $updateStmt = $db->prepare($updateQuery);
        $updateStmt->execute();

        $db->close();
        header("Location: login.php");
    } else {
        $userId = $row['id'];
        $main_currency = $row['main_currency'];
        $username = $row['username'];
        $language = $row['language'];

        session_regenerate_id(true);
        $_SESSION['username'] = $username;
        $_SESSION['loggedin'] = true;
        $_SESSION['main_currency'] = $main_currency;
        $_SESSION['userId'] = $userId;
        wallos_session_bind_credentials($db);
        setcookie('language', $language, [
            'expires' => $cookieExpire,
            'samesite' => 'Lax'
        ]);

        if (!isset($_COOKIE['sortOrder'])) {
            setcookie('sortOrder', 'next_payment', [
                'expires' => $cookieExpire,
                'samesite' => 'Lax'
            ]);
        }

        $query = "SELECT color_theme FROM settings";
        $stmt = $db->prepare($query);
        $result = $stmt->execute();
        $settings = $result->fetchArray(SQLITE3_ASSOC);
        setcookie('colorTheme', $settings['color_theme'], [
            'expires' => $cookieExpire,
            'samesite' => 'Lax',
        ]);

        $cookieValue = $username . "|" . "abc123ABC" . "|" . $main_currency;
        setcookie('wallos_login', $cookieValue, [
            'expires' => $cookieExpire,
            'samesite' => 'Lax',
            'httponly' => true,
        ]);

        $db->close();
        header("Location: .");
    }
}

if (isset($_SESSION['totp_user_id'])) {
    unset($_SESSION['totp_user_id']);
}

if (isset($_SESSION['token'])) {
    unset($_SESSION['token']);
}


$theme = "light";
$updateThemeSettings = false;
if (isset($_COOKIE['theme'])) {
    $theme = sanitize_theme_mode($_COOKIE['theme']);
} else {
    $updateThemeSettings = true;
}

$colorTheme = "blue";
if (isset($_COOKIE['colorTheme'])) {
    $colorTheme = sanitize_color_theme($_COOKIE['colorTheme']);
}

// Check if OIDC is enabled and resolve any environment overrides.
$password_login_disabled = false;
$oidcEnabled = false;
$oidcConfiguration = wallos_get_effective_oidc_configuration($db);
$oidcEnabled = $oidcConfiguration['enabled'] == 1 && $oidcConfiguration['is_configured'];
if ($oidcEnabled) {
    $oidcSettings = $oidcConfiguration['settings'];
    $oidc_name = $oidcSettings['name'] ?? '';
    $password_login_disabled = (int) $oidcSettings['password_login_disabled'] === 1;

    // Generate a CSRF-protecting state string
    $secondsInMonth = 30 * 24 * 60 * 60;
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => $secondsInMonth,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
    $state = bin2hex(random_bytes(16));
    $_SESSION['oidc_state'] = $state;

    $oidc_auth_url = wallos_oidc_authorization_url($oidcSettings, $state);
}

$loginFailed = false;
$loginThrottled = false;
// A single sign-on waiting to be linked needs the account's password, also
// where password sign-in is otherwise switched off.
$linkPending = $oidcEnabled ? wallos_oidc_pending_link() : null;
$showPasswordForm = !$password_login_disabled || $linkPending !== null;
$oidcLinkRequired = false;
$hasSuccessMessage = (isset($_GET['validated']) && $_GET['validated'] == "true") || (isset($_GET['registered']) && $_GET['registered'] == true) ? true : false;
$userEmailWaitingVerification = false;
$oidcEmailNotVerified = false;
if (isset($_POST['username']) && isset($_POST['password']) && !$showPasswordForm) {
    // SSO-only is enforced here, not just by hiding the form: a direct POST
    // must not be able to authenticate with a local password.
    $loginFailed = true;
} elseif (isset($_POST['username']) && isset($_POST['password'])) {
    $username = $_POST['username'];
    $password = $_POST['password'];
    $rememberMe = isset($_POST['remember']) ? true : false;

    $row = wallos_find_user_by_username($db, $username);
    // From here on the stored name: failures count per account however the name
    // was typed, and the session and the cookie are checked against it
    $username = $row['username'] ?? $username;

    // With password sign-in off, only the account being linked may use one
    if ($password_login_disabled && $row && (int) $row['id'] !== $linkPending['userId']) {
        $row = false;
    }

    if (wallos_login_is_throttled($db, $username, wallos_login_client_ip())) {
        $loginFailed = true;
        $loginThrottled = true;
    } elseif ($row) {
        $hashedPasswordFromDb = $row['password'];
        $userId = $row['id'];
        $main_currency = $row['main_currency'];
        $language = $row['language'];
        if (password_verify($password, $hashedPasswordFromDb)) {
            wallos_login_clear_failures($db, $username, wallos_login_client_ip());

            // Check if the user is in the email_verification table
            $query = "SELECT 1 FROM email_verification WHERE user_id = :userId";
            $stmt = $db->prepare($query);
            $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $result = $stmt->execute();
            $verificationMissing = $result->fetchArray(SQLITE3_ASSOC);

            // Check if the user has 2fa enabled
            $query = "SELECT totp_enabled FROM user WHERE id = :userId";
            $stmt = $db->prepare($query);
            $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
            $result = $stmt->execute();
            $totpEnabled = $result->fetchArray(SQLITE3_ASSOC);

            if ($verificationMissing) {
                $userEmailWaitingVerification = true;
                $loginFailed = true;
            } else {
                if ($totpEnabled['totp_enabled'] == 1) {
                    $_SESSION['totp_user_id'] = $userId;
                    if ($rememberMe) {
                        $_SESSION['pending_remember_me'] = true; // defer cookie until TOTP done
                    }
                    $db->close();
                    header("Location: totp.php");
                    exit();
                }

                // No TOTP — safe to create remember-me token now
                if ($rememberMe) {
                    $token = bin2hex(random_bytes(32));
                    $addLoginTokens = "INSERT INTO login_tokens (user_id, token) VALUES (:userId, :token)";
                    $addLoginTokensStmt = $db->prepare($addLoginTokens);
                    $addLoginTokensStmt->bindParam(':userId', $userId, SQLITE3_INTEGER);
                    $addLoginTokensStmt->bindValue(':token', wallos_hash_login_token($token), SQLITE3_TEXT);
                    $addLoginTokensStmt->execute();
                    $_SESSION['token'] = $token;
                    $cookieValue = $username . "|" . $token . "|" . $main_currency;
                    setcookie('wallos_login', $cookieValue, [
                        'expires' => $cookieExpire,
                        'samesite' => 'Lax',
                        'httponly' => true,
                    ]);
                }

                session_regenerate_id(true);
                $_SESSION['username'] = $username;
                $_SESSION['loggedin'] = true;
                $_SESSION['main_currency'] = $main_currency;
                $_SESSION['userId'] = $userId;
                wallos_session_bind_credentials($db);
                wallos_oidc_complete_link($db, $userId);
                setcookie('language', $language, [
                    'expires' => $cookieExpire,
                    'samesite' => 'Lax'
                ]);

                if (!isset($_COOKIE['sortOrder'])) {
                    setcookie('sortOrder', 'next_payment', [
                        'expires' => $cookieExpire,
                        'samesite' => 'Lax'
                    ]);
                }

                $query = "SELECT color_theme FROM settings WHERE user_id = :userId";
                $stmt = $db->prepare($query);
                $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
                $result = $stmt->execute();
                $settings = $result->fetchArray(SQLITE3_ASSOC);
                setcookie('colorTheme', $settings['color_theme'], [
                    'expires' => $cookieExpire,
                    'samesite' => 'Lax'
                ]);

                $db->close();
                header("Location: .");
                exit();
            }

        } else {
            $loginFailed = true;
            wallos_login_record_failure($db, $username, wallos_login_client_ip());
        }
    } else {
        $loginFailed = true;
        wallos_login_record_failure($db, $username, wallos_login_client_ip());
    }
}

//Check if registration is open
$registrations = false;
$resetPasswordEnabled = false;
if (!$password_login_disabled) {
    // Through the instance configuration, so that a mail server the deployment
    // owns offers the password reset link. Configured and invisible would be
    // the worst of the three possible outcomes.
    require_once 'includes/instance_config.php';
    $adminRow = wallos_get_admin_settings($db);
    $registrationsOpen = $adminRow['registrations_open'];
    $maxUsers = $adminRow['max_users'];

    if ($registrationsOpen == 1 && $maxUsers == 0) {
        $registrations = true;
    } else if ($registrationsOpen == 1 && $maxUsers > 0) {
        $userCountQuery = "SELECT COUNT(id) as userCount FROM user";
        $userCountResult = $db->query($userCountQuery);
        $userCountRow = $userCountResult->fetchArray(SQLITE3_ASSOC);
        $userCount = $userCountRow['userCount'];
        if ($userCount < $maxUsers) {
            $registrations = true;
        }
    }

    if ($adminRow['smtp_address'] != "" && $adminRow['server_url'] != "") {
        $resetPasswordEnabled = true;
    }
}


if (isset($_GET['error'])) {
    $oidcError = $_GET['error'];
    if (in_array($oidcError, ["oidc_user_not_found", "oidc_invalid_state", "oidc_email_not_verified", "oidc_invalid_config", "oidc_link_required"], true)) {
        $loginFailed = true;
        $oidcEmailNotVerified = $oidcError === "oidc_email_not_verified";
        $oidcLinkRequired = $oidcError === "oidc_link_required" && $linkPending !== null;
    }
}

?>
<!DOCTYPE html>
<html dir="<?= $languages[$lang]['dir'] ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="theme-color" content="<?= $theme == "light" ? "#FFFFFF" : "#12151C" ?>" id="theme-color" />
    <meta name="apple-mobile-web-app-title" content="Wallos">
    <title>Wallos - Subscription Tracker</title>
    <link rel="icon" type="image/png" href="images/icon/favicon.ico" sizes="16x16">
    <link rel="apple-touch-icon" href="images/icon/apple-touch-icon.png">
    <link rel="apple-touch-icon" sizes="152x152" href="images/icon/apple-touch-icon-152.png">
    <link rel="apple-touch-icon" sizes="180x180" href="images/icon/apple-touch-icon-180.png">
    <link rel="manifest" href="manifest.php">
    <link rel="stylesheet" href="styles/theme.css?<?= $version ?>">
    <link rel="stylesheet" href="styles/login.css?<?= $version ?>">
    <link rel="stylesheet" href="styles/themes/red.css?<?= $version ?>" id="red-theme" <?= $colorTheme != "red" ? "disabled" : "" ?>>
    <link rel="stylesheet" href="styles/themes/green.css?<?= $version ?>" id="green-theme" <?= $colorTheme != "green" ? "disabled" : "" ?>>
    <link rel="stylesheet" href="styles/themes/yellow.css?<?= $version ?>" id="yellow-theme" <?= $colorTheme != "yellow" ? "disabled" : "" ?>>
    <link rel="stylesheet" href="styles/themes/purple.css?<?= $version ?>" id="purple-theme" <?= $colorTheme != "purple" ? "disabled" : "" ?>>
    <link rel="stylesheet" href="styles/font-awesome.min.css">
    <link rel="stylesheet" href="styles/barlow.css">
    <link rel="stylesheet" href="styles/login-dark-theme.css?<?= $version ?>" id="dark-theme" <?= $theme == "light" ? "disabled" : "" ?>>
    <script type="text/javascript">
        window.update_theme_settings = "<?= $updateThemeSettings ?>";
        window.color_theme = <?= json_encode($colorTheme, JSON_HEX_TAG | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_APOS) ?>;
    </script>
    <script type="text/javascript" src="scripts/login.js?<?= $version ?>"></script>
    <script type="text/javascript" src="scripts/auth-theme.js?<?= $version ?>"></script>
    <script type="text/javascript" src="scripts/password-toggle.js?<?= $version ?>"></script>
</head>

<body class="<?= $languages[$lang]['dir'] ?>">
    <button type="button" class="theme-toggle" id="theme-toggle" title="<?= translate('theme', $i18n) ?>"
        aria-label="<?= translate('theme', $i18n) ?>">
        <i class="fa-solid <?= $theme == "dark" ? "fa-sun" : "fa-moon" ?>"></i>
    </button>
    <div class="content auth-split">
        <aside class="auth-brand" aria-hidden="true">
            <div class="auth-brand-logo">
                <?php include "images/siteicons/svg/logo.php"; ?>
            </div>
            <div class="auth-brand-text">
                <h1><?= translate('auth_tagline', $i18n) ?></h1>
                <p><?= translate('auth_tagline_sub', $i18n) ?></p>
            </div>
            <div class="auth-brand-footer">Wallos &mdash; Subscription Tracker</div>
        </aside>
        <section class="container">
            <header>
                <div class="logo-image" title="Wallos - Subscription Tracker">
                    <?php include "images/siteicons/svg/logo.php"; ?>
                </div>
                <p>
                    <?= translate('please_login', $i18n) ?>
                </p>
            </header>
            <form action="login.php" method="post">
                <?php if ($showPasswordForm) { ?>
                    <div class="form-group">
                        <label for="username"><?= translate('username', $i18n) ?>:</label>
                        <input type="text" id="username" name="username" autocomplete="username" required>
                    </div>
                    <div class="form-group">
                        <label for="password"><?= translate('password', $i18n) ?>:</label>
                        <input type="password" id="password" name="password" autocomplete="current-password" required>
                    </div>
                    <?php
                    if (!$demoMode) {
                        ?>
                        <div class="form-group-inline">
                            <input type="checkbox" id="remember" name="remember">
                            <label for="remember"><?= translate('stay_logged_in', $i18n) ?></label>
                        </div>
                        <?php
                    }
                    ?>
                    <div class="form-group">
                        <input type="submit" value="<?= translate('login', $i18n) ?>">
                    </div>
                <?php } ?>
                <div class="form-group">
                    <?php
                    if ($oidcEnabled) {
                        if (!$password_login_disabled) {
                            ?>
                            <span class="or-separator"><?= translate('or', $i18n) ?></span>
                            <?php
                        }
                        ?>
                        <a class="button secondary-button" href="<?= htmlspecialchars($oidc_auth_url) ?>">
                            <?= translate('login_with', $i18n) ?>     <?= htmlspecialchars($oidc_name) ?>
                        </a>
                        <?php
                    }
                    ?>
                </div>
                <?php
                if ($loginFailed) {
                    ?>
                    <ul class="error-box">
                        <?php
                        if ($userEmailWaitingVerification) {
                            ?>
                            <li><i
                                    class="fa-solid fa-triangle-exclamation"></i><?= translate('user_email_waiting_verification', $i18n) ?>
                            </li>
                            <?php
                        } elseif ($loginThrottled) {
                            ?>
                            <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('too_many_login_attempts', $i18n) ?></li>
                            <?php
                        } elseif ($oidcLinkRequired) {
                            ?>
                            <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('oidc_link_required', $i18n) ?></li>
                            <?php
                        } elseif ($oidcEmailNotVerified) {
                            ?>
                            <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('oidc_email_not_verified', $i18n) ?></li>
                            <?php
                        } else {
                            ?>
                            <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('login_failed', $i18n) ?></li>
                            <?php
                        }
                        ?>
                    </ul>
                    <?php
                }
                if ($hasSuccessMessage) {
                    ?>
                    <ul class="success-box">
                        <?php
                        if (isset($_GET['validated']) && $_GET['validated'] == "true") {
                            ?>
                            <li><i class="fa-solid fa-check"></i><?= translate('email_verified', $i18n) ?></li>
                            <?php
                        } else if (isset($_GET['registered']) && $_GET['registered']) {
                            ?>
                                <li><i class="fa-solid fa-check"></i><?= translate('registration_successful', $i18n) ?></li>
                                <?php
                                if (isset($_GET['requireValidation']) && $_GET['requireValidation'] == true) {
                                    ?>
                                    <li><?= translate('user_email_waiting_verification', $i18n) ?></li>
                                <?php
                                }
                        }
                        ?>
                    </ul>
                    <?php
                }

                if ($resetPasswordEnabled) {
                    ?>
                    <div class="login-form-link">
                        <a href="passwordreset.php"><?= translate('forgot_password', $i18n) ?></a>
                    </div>
                    <?php
                }
                ?>
                <?php
                if ($registrations) {
                    ?>
                    <div class="login-form-link account-switch">
                        <span><?= translate('no_account_yet', $i18n) ?></span>
                        <a href="registration.php"><?= translate('register', $i18n) ?></a>
                    </div>
                    <?php
                }
                ?>
            </form>
        </section>
    </div>
</body>

</html>
