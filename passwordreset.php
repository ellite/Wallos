<?php

require_once 'includes/connect.php';
require_once 'includes/checkuser.php';
require_once 'includes/session_identity.php';

require_once 'includes/i18n/languages.php';
require_once 'includes/i18n/getlang.php';
require_once 'includes/i18n/' . $lang . '.php';

require_once 'includes/version.php';

$secondsInMonth = 30 * 24 * 60 * 60;
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => $secondsInMonth,             
        'httponly' => true,          
        'samesite' => 'Lax'          
    ]);
    session_start();
}
// Signed-in users may also request a reset. Setting a password still requires
// the independent, unexpired token delivered to the account's email address.

$requestMode = true;
$resetMode = false;

$theme = "light";
if (isset($_COOKIE['theme'])) {
    $theme = $_COOKIE['theme'];
}

$colorTheme = "blue";
if (isset($_COOKIE['colorTheme'])) {
    $colorTheme = $_COOKIE['colorTheme'];
}

require_once 'includes/instance_config.php';
$settings = wallos_get_admin_settings($db);
if ($settings['smtp_address'] == "" || $settings['server_url'] == "") {
    header("Location: .");
    exit();
} else {
    $resetPasswordEnabled = true;
}

$hasSuccessMessage = false;
$hasErrorMessage = false;
$passwordsMismatch = false;
$hideForm = false;

if (isset($_POST['email']) && $_POST['email'] != "" && isset($_GET['submit']) && $_GET['submit'] && !(isset($_GET['token'])) && !(isset($_POST['token']))) {
    $requestMode = true;
    $resetMode = false;
    $email = $_POST['email'];

    $stmt = $db->prepare("SELECT * FROM user WHERE email = :email");
    $stmt->bindValue(':email', $email, SQLITE3_TEXT);
    $user = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    $issueFailed = false;

    if ($user) {
        // The delete and the insert are one unit of work. Unwrapped, a failing
        // insert after a succeeding delete leaves the account with no token at
        // all: the old one is gone, the new one never arrived, and the person
        // has just been told the mail is on its way. That account cannot be
        // recovered until someone notices.
        $db->exec('BEGIN');

        $issued = false;
        $stmt = $db->prepare("DELETE FROM password_resets WHERE email = :email");

        if ($stmt !== false) {
            $stmt->bindValue(':email', $email, SQLITE3_TEXT);

            if ($stmt->execute() !== false) {
                $token = bin2hex(random_bytes(32));

                $stmt = $db->prepare("INSERT INTO password_resets (user_id, email, token) VALUES (:user_id, :email, :token)");

                if ($stmt !== false) {
                    $stmt->bindValue(':user_id', $user['id'], SQLITE3_INTEGER);
                    $stmt->bindValue(':email', $email, SQLITE3_TEXT);
                    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
                    $issued = $stmt->execute() !== false;
                }
            }
        }

        if ($issued) {
            $issued = $db->exec('COMMIT') !== false;
        } else {
            $db->exec('ROLLBACK');
        }

        if (!$issued) {
            error_log('Wallos password reset: no token was issued for ' . $email
                . '; any previous token was left in place: ' . $db->lastErrorMsg());
            $issueFailed = true;
        }
    }

    // Still unconditional when the address is simply unknown: answering
    // differently for a known and an unknown address is how a reset form
    // becomes an account enumeration oracle. Only a genuine failure to store
    // the token changes the answer, because there the promise of a mail is
    // one the application cannot keep.
    if ($issueFailed) {
        $hasErrorMessage = true;
    } else {
        $hasSuccessMessage = true;
    }
}

if (isset($_GET['token']) && $_GET['token'] != "" && isset($_GET['email']) && $_GET['email'] != "") {
    $requestMode = false;
    $resetMode = true;
    $token = $_GET['token'];
    $email = $_GET['email'];
    $matchCount = "SELECT COUNT(*) FROM password_resets WHERE token = :token AND email = :email AND created_at > datetime('now', '-1 hour')";
    $stmt = $db->prepare($matchCount);
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $stmt->bindValue(':email', $email, SQLITE3_TEXT);
    $count = $stmt->execute()->fetchArray(SQLITE3_NUM);
    if ($count[0] == 0) {
        $hasErrorMessage = true;
        $hideForm = true;
    }
}

if (isset($_POST['password']) && $_POST['password'] != "" && isset($_POST['confirm_password']) && $_POST['confirm_password'] != "" && isset($_GET['submit']) && $_GET['submit']) {
    $requestMode = false;
    $resetMode = true;
    $password = $_POST['password'];
    $confirmPassword = $_POST['confirm_password'];
    $token = $_POST['token'];
    $email = $_POST['email'];
    $resetQuery = "SELECT * FROM password_resets WHERE token = :token AND email = :email AND created_at > datetime('now', '-1 hour')";
    $stmt = $db->prepare($resetQuery);
    $stmt->bindValue(':token', $token, SQLITE3_TEXT);
    $stmt->bindValue(':email', $email, SQLITE3_TEXT);
    $reset = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

    if ($reset) {
        $stmt = $db->prepare("SELECT * FROM user WHERE email = :email");
        $stmt->bindValue(':email', $reset['email'], SQLITE3_TEXT);
        $result = $stmt->execute();
        $user = $result->fetchArray(SQLITE3_ASSOC);
        
        if ($password == $confirmPassword) {
            // The other half of the same file. Neither write was checked and
            // the success message was unconditional, so a failed UPDATE still
            // consumed the token: the person is told the password was changed,
            // the old one goes on working, and the one link back in has been
            // spent. There is then no way to ask for another without an
            // administrator.
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $db->prepare("UPDATE user SET password = :password, local_password_set = 1 WHERE id = :id");
            $passwordChanged = false;

            if ($stmt !== false) {
                $stmt->bindValue(':password', $passwordHash, SQLITE3_TEXT);
                $stmt->bindValue(':id', $user['id'], SQLITE3_INTEGER);
                // changes() as well as the result: a statement that ran but
                // matched no row changed no password either.
                $passwordChanged = $stmt->execute() !== false && $db->changes() > 0;
            }

            if (!$passwordChanged) {
                error_log('Wallos password reset: the password was not changed for user '
                    . $user['id'] . ': ' . $db->lastErrorMsg());
                $hasErrorMessage = true;
            } else {
                // Whoever held an old remember-me login must not outlive the
                // reset: it is what people do when an account may be taken.
                $stmt = $db->prepare("DELETE FROM login_tokens WHERE user_id = :id");
                if ($stmt !== false) {
                    $stmt->bindValue(':id', $user['id'], SQLITE3_INTEGER);
                    if ($stmt->execute() === false) {
                        error_log('Wallos password reset: remember-me logins were not cleared: '
                            . $db->lastErrorMsg());
                    }
                }

                // The new hash ends every signed-in session of this account.
                // A reset done from this account's own signed-in browser keeps
                // that one browser signed in.
                if (session_status() === PHP_SESSION_ACTIVE && (int) ($_SESSION['userId'] ?? 0) === (int) $user['id']) {
                    wallos_session_bind_credentials($db);
                }

                // Only now is the token spent. A token that survives a failed
                // reset can be used again; one consumed by a failed reset
                // cannot, and the user has no way to tell which happened.
                $stmt = $db->prepare("DELETE FROM password_resets WHERE token = :token");

                if ($stmt !== false) {
                    $stmt->bindValue(':token', $token, SQLITE3_TEXT);

                    if ($stmt->execute() === false) {
                        // The password did change, so this is not a failure the
                        // user can act on, but the token now outlives its use.
                        error_log('Wallos password reset: the used token was not cleared: '
                            . $db->lastErrorMsg());
                    }
                }

                $hasSuccessMessage = true;
                $hideForm = true;
            }
        } else {
            $hasErrorMessage = true;
            $passwordsMismatch = true;
        }
    } else {
        $hasSuccessMessage = false;
        $hasErrorMessage = true;
    }
}

?>
<!DOCTYPE html>
<html dir="<?= $languages[$lang]['dir'] ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="theme-color" content="<?= $theme == "light" ? "#FFFFFF" : "#12151C" ?>" />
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
                    <?= translate('reset_password', $i18n) ?>
                </p>
            </header>
            <form action="passwordreset.php?submit=true" method="post">
                <?php
                if ($requestMode) {
                    if (!$hideForm) {
                        ?>
                        <div class="form-group">
                            <label for="email"><?= translate('email', $i18n) ?>:</label>
                            <input type="text" id="email" name="email" autocomplete="email" required>
                        </div>
                        <div class="form-group">
                            <input type="submit" value="<?= translate('reset_password', $i18n) ?>">
                        </div>
                        <?php
                    }
                    if ($hasSuccessMessage) {
                        ?>
                        <ul class="success-box">
                            <li><i class="fa-solid fa-check"></i><?= translate('reset_sent_check_email', $i18n) ?></li>
                        </ul>
                        <?php
                    }
                    if ($hasErrorMessage) {
                        ?>
                        <ul class="error-box">
                            <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('error', $i18n) ?></li>
                        </ul>
                        <?php
                    }
                }
                if ($resetMode) {
                    if (!$hideForm) {
                        ?>
                        <div class="form-group">
                            <input type="hidden" name="token" value="<?= htmlspecialchars($token ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="email" value="<?= htmlspecialchars($email ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <label for="password"><?= translate('password', $i18n) ?>:</label>
                            <input type="password" id="password" name="password" autocomplete="new-password" required>
                        </div>
                        <div class="form-group">
                            <label for="confirm_password"><?= translate('confirm_password', $i18n) ?>:</label>
                            <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>
                        </div>
                        <div class="form-group">
                            <input type="submit" value="<?= translate('reset_password', $i18n) ?>">
                        </div>
                        <?php
                    }
                    if ($hasErrorMessage) {
                        if ($passwordsMismatch) {
                            ?>
                            <ul class="error-box">
                                <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('passwords_dont_match', $i18n) ?>
                                </li>
                            </ul>
                            <?php
                        } else {
                            ?>
                            <ul class="error-box">
                                <li><i class="fa-solid fa-triangle-exclamation"></i><?= translate('error', $i18n) ?></li>
                            </ul>
                            <?php
                        }
                    }
                    if ($hasSuccessMessage) {
                        ?>
                        <ul class="success-box">
                            <li><i class="fa-solid fa-check"></i><?= translate('password_reset_successful', $i18n) ?></li>
                        </ul>
                        <?php
                    }
                }
                ?>
                <div class="login-form-link">
                    <a href="login.php"><?= translate('login', $i18n) ?></a>
                </div>
            </form>
        </section>
    </div>
    <script type="text/javascript">
        function openRegitrationPage() {
            window.location.href = "registration.php";
        }
    </script>
</body>

</html>