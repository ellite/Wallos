<?php
require_once WALLOS_ROOT . '/includes/local_password.php';

function oidc_password_form($state, $canResetLocalPassword)
{
    require_once WALLOS_ROOT . '/includes/i18n/getlang.php';
    require WALLOS_ROOT . '/includes/i18n/en.php';
    $userData = ['local_password_set' => $state];
    $demoMode = false;
    ob_start();
    require WALLOS_ROOT . '/includes/profile_password_fields.php';
    return ob_get_clean();
}

wallos_test('OIDC password migration preserves hashes and does not guess legacy account origins (#1333)', function () {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec('CREATE TABLE user (id INTEGER PRIMARY KEY, password TEXT, oidc_sub TEXT)');
    $db->exec("INSERT INTO user VALUES (1, 'local-hash', NULL), (2, 'linked-hash', 'linked'), (3, 'random-hash', 'created')");
    require WALLOS_ROOT . '/migrations/000072.php';
    assert_same(1, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'), 'local account retains known password status');
    foreach ([2 => 'linked-hash', 3 => 'random-hash'] as $id => $hash) {
        $row = $db->querySingle('SELECT * FROM user WHERE id = ' . $id, true);
        assert_same(null, $row['local_password_set'], 'legacy OIDC history remains unknown');
        assert_same($hash, $row['password'], 'migration leaves credentials untouched');
    }
    $db->exec("INSERT INTO user (id, password) VALUES (4, 'new-local-hash')");
    assert_same(1, $db->querySingle('SELECT local_password_set FROM user WHERE id = 4'), 'new local accounts default to known password');
    $db->close();
});

wallos_test('profile password guard refuses OIDC-only users and verifies local and legacy passwords (#1333)', function () {
    $hash = password_hash('old-password', PASSWORD_DEFAULT);
    assert_same('oidc_password_managed', wallos_profile_password_error(['local_password_set' => 0, 'password' => $hash], 'old-password'), 'OIDC-only flag refuses changes even with generated password');
    foreach ([1, null] as $state) {
        $user = ['local_password_set' => $state, 'password' => $hash];
        assert_same('current_password_incorrect', wallos_profile_password_error($user, ''), 'session alone cannot change password');
        assert_same('current_password_incorrect', wallos_profile_password_error($user, 'wrong-password'), 'wrong current password refused');
        assert_same(null, wallos_profile_password_error($user, 'old-password'), 'known password remains usable');
    }
});

wallos_test('profile offers usable password controls for each account shape (#1333)', function () {
    $local = oidc_password_form(1, false);
    assert_contains('name="current_password"', $local, 'local and linked accounts retain current password field');
    assert_true(strpos($local, 'managed by your identity provider') === false, 'local account has no misleading OIDC notice');
    $oidc = oidc_password_form(0, true);
    assert_true(strpos($oidc, 'type="password"') === false, 'auto-created account has no impossible password form');
    assert_contains('managed by your identity provider', $oidc, 'explains where password is managed');
    assert_contains('href="passwordreset.php"', $oidc, 'email reset link offered when enabled');
    assert_true(strpos(oidc_password_form(0, false), 'href="passwordreset.php"') === false, 'OIDC-only deployment does not offer local password recovery');
    $legacy = oidc_password_form(null, true);
    assert_contains('name="current_password"', $legacy, 'legacy linked account can still use existing password');
    assert_contains('never set a local password', $legacy, 'legacy auto-created account receives recovery guidance');
    assert_contains('href="passwordreset.php"', $legacy, 'legacy users get an actionable recovery route');
});

function oidc_profile_save_request($databaseFile, $post)
{
    $script = <<<'CODE'
chdir($argv[1] . '/endpoints/user');
$db = new SQLite3($argv[2]);
$userId = 1;
$demoMode = false;
$mainCurrencyId = 101;
$_COOKIE['language'] = 'en';
require '../../includes/i18n/languages.php';
require '../../includes/i18n/getlang.php';
require '../../includes/i18n/en.php';
session_save_path(sys_get_temp_dir());
require '../../libs/csrf.php';
$_SESSION = ['loggedin' => true, 'username' => 'alice', 'csrf_token' => 'test-csrf'];
$_POST = json_decode($argv[3], true);
$_FILES = [];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['PHP_SELF'] = '/endpoints/user/save_user.php';
$source = file_get_contents('save_user.php');
$source = str_replace("require_once '../../includes/connect_endpoint.php';", '', $source);
eval('?>' . $source);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($post)));
    return json_decode($output, true);
}

wallos_test('profile endpoint blocks forged OIDC password updates but permits ordinary profile edits (#1333)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $hash = password_hash('old-password', PASSWORD_DEFAULT);
    $stmt = $db->prepare("UPDATE user SET password = ?, local_password_set = 0, oidc_sub = 'oidc-alice' WHERE id = 1");
    $stmt->bindValue(1, $hash, SQLITE3_TEXT);
    $stmt->execute();
    $post = ['firstname' => 'Alice', 'lastname' => 'Test', 'email' => 'alice@example.com',
        'avatar' => 'images/avatars/0.svg', 'main_currency' => 101, 'language' => 'en', 'csrf_token' => 'test-csrf'];
    $response = oidc_profile_save_request($file, $post + ['password' => 'new-password', 'confirm_password' => 'new-password', 'current_password' => 'old-password', 'local_password_set' => 1]);
    assert_same(false, $response['success'] ?? null, 'forged request denied');
    assert_same('Your password is managed by your identity provider.', $response['message'] ?? null, 'clear refusal');
    assert_same($hash, $db->querySingle('SELECT password FROM user WHERE id = 1'), 'password preserved');
    $response = oidc_profile_save_request($file, $post);
    assert_same(true, $response['success'] ?? null, 'non-password profile edits still work');
    foreach ([1, null] as $state) {
        $db->exec('UPDATE user SET local_password_set = ' . ($state === null ? 'NULL' : '1') . ' WHERE id = 1');
        $response = oidc_profile_save_request($file, $post + ['password' => 'new-password', 'confirm_password' => 'new-password', 'current_password' => 'wrong']);
        assert_same(false, $response['success'] ?? null, 'local or legacy wrong current password rejected');
    }
    $response = oidc_profile_save_request($file, $post + ['password' => 'new-password', 'confirm_password' => 'new-password', 'current_password' => 'old-password']);
    assert_same(true, $response['success'] ?? null, 'legacy linked user changes password with proof');
    assert_same(1, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'), 'proven password resolves legacy uncertainty');
    assert_true(password_verify('new-password', $db->querySingle('SELECT password FROM user WHERE id = 1')), 'new password saved');
    $db->close();
});

function oidc_password_reset_request($databaseFile, $post)
{
    $script = <<<'CODE'
chdir($argv[1]);
$db = new SQLite3($argv[2]);
session_save_path(sys_get_temp_dir());
session_start();
$_SESSION = ['loggedin' => true, 'userId' => 1];
putenv('WALLOS_SMTP_HOST=mail.example.test');
putenv('WALLOS_SERVER_URL=https://wallos.example.test');
$_POST = json_decode($argv[3], true);
$_GET = $_POST ? ['submit' => 'true'] : [];
$source = file_get_contents('passwordreset.php');
$source = substr($source, 0, strpos($source, '?>'));
$source = str_replace("require_once 'includes/connect.php';", '', $source);
eval('?>' . $source);
echo json_encode(['success' => $hasSuccessMessage, 'error' => $hasErrorMessage, 'request_mode' => $requestMode]);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($post)));
    return json_decode($output, true);
}

wallos_test('email reset works while signed in and requires a valid token to create a local password (#1333)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("UPDATE user SET local_password_set = 0, oidc_sub = 'oidc-alice' WHERE id = 1");
    $db->exec("INSERT INTO password_resets (user_id, email, token) VALUES (1, 'alice@example.com', 'email-proof')");
    $response = oidc_password_reset_request($file, []);
    assert_same(true, $response['request_mode'] ?? null, 'profile recovery link opens reset page while authenticated');
    $post = ['email' => 'alice@example.com', 'token' => 'invalid', 'password' => 'new-password', 'confirm_password' => 'new-password'];
    $response = oidc_password_reset_request($file, $post);
    assert_same(false, $response['success'] ?? null, 'session alone cannot create local password');
    assert_same(0, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'), 'invalid token preserves marker');
    $db->exec("UPDATE password_resets SET created_at = datetime('now', '-2 hours')");
    $post['token'] = 'email-proof';
    assert_same(false, oidc_password_reset_request($file, $post)['success'] ?? null, 'expired token refused');
    $db->exec("UPDATE password_resets SET created_at = CURRENT_TIMESTAMP");
    $response = oidc_password_reset_request($file, $post);
    assert_same(true, $response['success'] ?? null, 'valid email proof sets local password');
    $user = $db->querySingle('SELECT * FROM user WHERE id = 1', true);
    assert_same(1, $user['local_password_set'], 'email reset atomically marks password as known');
    assert_same(null, wallos_profile_password_error($user, 'new-password'), 'new password enables normal profile password changes');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM password_resets'), 'reset token consumed');
    assert_same(false, oidc_password_reset_request($file, $post)['success'] ?? null, 'used token cannot be replayed');
    $db->close();
});

wallos_test('OIDC auto-creation records the absence of a usable local password (#1333)', function () {
    $file = wallos_test_database();
    $script = <<<'CODE'
chdir($argv[1]);
$db = new SQLite3($argv[2]);
$userInfo = ['name' => 'OIDC User'];
$username = 'oidc-user';
$email = 'oidc@example.com';
$oidcSub = 'oidc-created';
$source = file_get_contents('includes/oidc/oidc_create_user.php');
$source = str_replace("require_once('oidc_login.php');", '', $source);
$source = str_replace('__DIR__', var_export($argv[1] . '/includes/oidc', true), $source);
eval('?>' . $source);
CODE;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($file), $output, $status);
    assert_same(0, $status, 'real OIDC provisioning code completes');
    $db = new SQLite3($file);
    $user = $db->querySingle("SELECT * FROM user WHERE username = 'oidc-user'", true);
    assert_same(0, $user['local_password_set'] ?? null, 'auto-created user is explicitly marked');
    assert_same('oidc_password_managed', wallos_profile_password_error($user, ''), 'session cannot set a local password');
    $db->close();
});

function oidc_password_profile_recovery($databaseFile, $environment)
{
    $script = <<<'CODE'
chdir($argv[1]);
$db = new SQLite3($argv[2]);
// Exercise production configuration resolution without network discovery or
// inheriting the developer machine's identity provider and SMTP credentials.
foreach (array_keys(getenv()) as $name) {
    if (str_starts_with($name, 'OIDC_') || str_starts_with($name, 'WALLOS_')) putenv($name);
}
foreach (json_decode($argv[3], true) as $name => $value) putenv($name . '=' . $value);
require 'includes/i18n/languages.php';
require 'includes/i18n/getlang.php';
require 'includes/i18n/en.php';
$userData = $db->querySingle('SELECT * FROM user WHERE id = 1', true);
$demoMode = false;
$source = file_get_contents('profile.php');
$source = substr($source, 0, strpos($source, '// Fetch the avatars'));
$source = str_replace("require_once 'includes/header.php';", '', $source);
eval('?>' . $source);
ob_start();
require 'includes/profile_password_fields.php';
$html = ob_get_clean();
echo json_encode(['reset_link' => str_contains($html, 'href="passwordreset.php"'),
    'password_fields' => str_contains($html, 'name="current_password"')]);
CODE;
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
        . ' ' . escapeshellarg(WALLOS_ROOT) . ' ' . escapeshellarg($databaseFile)
        . ' ' . escapeshellarg(json_encode($environment)));
    return json_decode($output, true);
}

wallos_test('profile recovery link respects actual OIDC policy and mail configuration (#1333)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $environment = ['OIDC_ENABLED' => '1', 'OIDC_DISABLE_PASSWORD_LOGIN' => '0',
        'OIDC_CLIENT_ID' => 'test-client', 'OIDC_AUTH_URL' => 'https://idp.example.test/auth',
        'OIDC_TOKEN_URL' => 'https://idp.example.test/token', 'OIDC_USERINFO_URL' => 'https://idp.example.test/userinfo',
        'OIDC_REDIRECT_URL' => 'https://wallos.example.test',
        'WALLOS_SMTP_HOST' => 'mail.example.test', 'WALLOS_SERVER_URL' => 'https://wallos.example.test'];
    foreach ([0, null] as $state) {
        $db->exec('UPDATE user SET local_password_set = ' . ($state === null ? 'NULL' : '0') . ' WHERE id = 1');
        foreach ([
            [$environment, true, 'password login and mail configured'],
            [array_replace($environment, ['OIDC_DISABLE_PASSWORD_LOGIN' => '1']), false, 'OIDC-only deployment'],
            [array_replace($environment, ['WALLOS_SMTP_HOST' => '']), false, 'mail not configured'],
            [array_replace($environment, ['WALLOS_SERVER_URL' => '']), false, 'public URL not configured'],
            [array_replace($environment, ['OIDC_ENABLED' => '0', 'OIDC_DISABLE_PASSWORD_LOGIN' => '1']), true, 'disabled OIDC does not disable password login'],
        ] as [$configuration, $expectedLink, $reason]) {
            $rendered = oidc_password_profile_recovery($file, $configuration);
            assert_same($expectedLink, $rendered['reset_link'] ?? null, $reason);
            assert_same($state === null, $rendered['password_fields'] ?? null, 'only unknown legacy accounts keep password controls');
        }
    }
    $db->close();
});

wallos_test('local and OIDC-linked accounts both require current password and matching confirmation (#1333)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $hash = password_hash('old-password', PASSWORD_DEFAULT);
    $post = ['firstname' => 'Alice', 'lastname' => 'Test', 'email' => 'alice@example.com',
        'avatar' => 'images/avatars/0.svg', 'main_currency' => 101, 'language' => 'en',
        'csrf_token' => 'test-csrf', 'password' => 'new-password', 'confirm_password' => 'new-password'];
    foreach ([null, 'linked-identity'] as $subject) {
        $stmt = $db->prepare('UPDATE user SET password = ?, local_password_set = 1, oidc_sub = ? WHERE id = 1');
        $stmt->bindValue(1, $hash, SQLITE3_TEXT);
        $stmt->bindValue(2, $subject, $subject === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->execute();
        foreach ([[], ['current_password' => 'wrong'],
            ['current_password' => 'old-password', 'confirm_password' => 'different']] as $invalid) {
            $response = oidc_profile_save_request($file, array_replace($post, $invalid));
            assert_same(false, $response['success'] ?? null, 'session, wrong password, or confirmation mismatch cannot change credentials');
            assert_same($hash, $db->querySingle('SELECT password FROM user WHERE id = 1'), 'refusal preserves password');
        }
        $response = oidc_profile_save_request($file, $post + ['current_password' => 'old-password']);
        assert_same(true, $response['success'] ?? null, 'correct local password works regardless of OIDC linkage');
        assert_true(password_verify('new-password', $db->querySingle('SELECT password FROM user WHERE id = 1')), 'new password persisted');
    }
    $db->close();
});

wallos_test('failed email reset keeps OIDC-only state and allows retry with the same verified token (#1333)', function () {
    $file = wallos_test_database();
    $db = new SQLite3($file);
    wallos_test_create_user($db, 1, 'alice');
    $db->exec("UPDATE user SET local_password_set = 0, oidc_sub = 'oidc-alice' WHERE id = 1");
    $db->exec("INSERT INTO password_resets (user_id, email, token) VALUES (1, 'alice@example.com', 'email-proof')");
    $db->exec("INSERT INTO login_tokens (user_id, token) VALUES (1, 'remember-me-proof')");
    $post = ['email' => 'alice@example.com', 'token' => 'email-proof',
        'password' => 'new-password', 'confirm_password' => 'new-password'];
    foreach ([['email' => 'other@example.com'], ['confirm_password' => 'different']] as $invalid) {
        $response = oidc_password_reset_request($file, array_replace($post, $invalid));
        assert_same(false, $response['success'] ?? null, 'token is tied to email and confirmation must match');
        assert_same(0, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'), 'rejected reset cannot mark a password as known');
    }
    $db->exec("CREATE TRIGGER reject_password_reset BEFORE UPDATE OF password ON user BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    $response = oidc_password_reset_request($file, $post);
    assert_same(false, $response['success'] ?? null, 'database failure is not reported as success');
    $user = $db->querySingle('SELECT * FROM user WHERE id = 1', true);
    assert_same('x', $user['password'], 'failure preserves password');
    assert_same(0, $user['local_password_set'], 'failure preserves OIDC-only marker');
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM password_resets'), 'failed reset preserves token for retry');
    assert_same(1, $db->querySingle('SELECT COUNT(*) FROM login_tokens'), 'failed reset leaves existing login intact');
    $db->exec('DROP TRIGGER reject_password_reset');
    assert_same(true, oidc_password_reset_request($file, $post)['success'] ?? null, 'same token succeeds after failure is resolved');
    assert_same(1, $db->querySingle('SELECT local_password_set FROM user WHERE id = 1'), 'successful retry enables local password');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM login_tokens'), 'successful reset revokes remember-me tokens');
    assert_same(0, $db->querySingle('SELECT COUNT(*) FROM password_resets'), 'successful reset consumes email proof');
    $db->close();
});

wallos_test('single sign-on links an existing account only after its password', function () {
    require_once WALLOS_ROOT . '/includes/oidc/pending_link.php';
    $db = wallos_test_open_database();
    $db->exec("INSERT INTO user (id, username, email, password, main_currency) VALUES (7, 'bob', 'carol@example.com', 'x', 1)");
    $sub = function () use ($db) {
        return $db->querySingle('SELECT oidc_sub FROM user WHERE id = 7');
    };
    $_SESSION = [];

    wallos_oidc_request_link(7, 'carol-sub');
    assert_same(null, $sub(), 'nothing is linked yet');
    wallos_oidc_complete_link($db, 8);
    assert_same(null, $sub(), 'someone else signing in links nothing');
    assert_same(null, wallos_oidc_pending_link(), 'and ends the request');

    wallos_oidc_request_link(7, 'carol-sub');
    $_SESSION['oidc_link']['at'] -= WALLOS_OIDC_LINK_SECONDS + 1;
    wallos_oidc_complete_link($db, 7);
    assert_same(null, $sub(), 'an old request has lapsed');

    wallos_oidc_request_link(7, 'carol-sub');
    wallos_oidc_complete_link($db, 7);
    assert_same('carol-sub', $sub(), 'linked once the account has signed in');

    $callback = file_get_contents(WALLOS_ROOT . '/includes/oidc/handle_oidc_callback.php');
    assert_contains("\$userData['local_password_set'] !== 0", $callback, 'matching address alone is not enough');
    $_SESSION = [];
    $db->close();
});
