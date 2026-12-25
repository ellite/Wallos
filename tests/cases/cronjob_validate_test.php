<?php
/*
  HTTP access to endpoints/cronjobs/*.php must enforce wallos_session_identity_is_current($db)
  in addition to userId === 1, and reset stale sessions on failure, while preserving
  CLI and WALLOS_ADMIN_JOB invocations.
*/

function cronjob_validate_copy_dir($src, $dst)
{
    mkdir($dst, 0700, true);
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $target = $dst . '/' . $items->getSubPathname();
        if ($item->isDir()) {
            @mkdir($target, 0700, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

function cronjob_validate_http_get($url, $cookieFile)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, (string) $body];
}

wallos_test('cronjobs/validate.php rejects stale admin sessions, allows fresh admin, and preserves CLI and WALLOS_ADMIN_JOB', function () {
    $root = WALLOS_TEST_TMP . '/cronjob-validate-' . uniqid('', true);
    cronjob_validate_copy_dir(WALLOS_ROOT . '/endpoints/cronjobs', "$root/endpoints/cronjobs");
    cronjob_validate_copy_dir(WALLOS_ROOT . '/includes', "$root/includes");
    mkdir("$root/db", 0700, true);
    copy(wallos_test_database(), "$root/db/wallos.db");

    $db = new SQLite3("$root/db/wallos.db");
    $db->busyTimeout(5000);
    wallos_test_create_user($db, 1, 'admin');
    wallos_test_create_user($db, 2, 'bob');
    $db->exec("UPDATE user SET password = 'hash-admin-1' WHERE id = 1");
    $db->exec("UPDATE user SET password = 'hash-bob-1' WHERE id = 2");

    file_put_contents("$root/_test_login.php", <<<'PHP'
<?php
require_once __DIR__ . '/includes/connect_endpoint_crontabs.php';
require_once __DIR__ . '/includes/session_identity.php';
session_start();
$_SESSION['loggedin'] = true;
$_SESSION['userId'] = (int) ($_GET['id'] ?? 1);
$_SESSION['username'] = (string) ($_GET['username'] ?? 'admin');
wallos_session_bind_credentials($db);
echo 'LOGGED_IN';
PHP
    );

    file_put_contents("$root/_test_admin_job.php", <<<'PHP'
<?php
define('WALLOS_ADMIN_JOB', true);
chdir(__DIR__ . '/endpoints/cronjobs');
require __DIR__ . '/endpoints/cronjobs/cleanupresettokens.php';
PHP
    );

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $process = proc_open(
        [PHP_BINARY, '-S', $address, '-t', $root],
        [1 => ['file', "$root/server.log", 'a'], 2 => ['file', "$root/server.log", 'a']],
        $pipes
    );
    register_shutdown_function(function () use ($process) {
        if (is_resource($process)) {
            proc_terminate($process);
        }
    });

    for ($i = 0; $i < 100 && !@fsockopen(...explode(':', $address)); $i++) {
        usleep(50000);
    }

    $baseUrl = "http://$address";
    $anonCookies = "$root/anon.cookies";
    $adminCookies = "$root/admin.cookies";
    $bobCookies = "$root/bob.cookies";

    // 1. Unauthenticated HTTP request is rejected.
    [$status, $body] = cronjob_validate_http_get("$baseUrl/endpoints/cronjobs/cleanupresettokens.php", $anonCookies);
    assert_same('Unauthorized', trim($body), 'unauthenticated HTTP request is rejected');

    // 2. Fresh admin session (userId === 1 with current credential_stamp) succeeds.
    [, $loginBody] = cronjob_validate_http_get("$baseUrl/_test_login.php?id=1&username=admin", $adminCookies);
    assert_same('LOGGED_IN', trim($loginBody), 'admin session established');

    [$status, $body] = cronjob_validate_http_get("$baseUrl/endpoints/cronjobs/cleanupresettokens.php", $adminCookies);
    assert_not_contains('Unauthorized', $body, 'fresh admin session is allowed');
    assert_contains('password reset tokens', $body, 'cronjob ran for fresh admin session');

    // 3. After admin password changes, the previously valid admin session is rejected and reset.
    $db->exec("UPDATE user SET password = 'hash-admin-2' WHERE id = 1");
    [$status, $body] = cronjob_validate_http_get("$baseUrl/endpoints/cronjobs/cleanupresettokens.php", $adminCookies);
    assert_same('Unauthorized', trim($body), 'stale admin session after password change is rejected');

    // Even if the password hash were reverted, the reset session cannot be reused.
    $db->exec("UPDATE user SET password = 'hash-admin-1' WHERE id = 1");
    [$status, $body] = cronjob_validate_http_get("$baseUrl/endpoints/cronjobs/cleanupresettokens.php", $adminCookies);
    assert_same('Unauthorized', trim($body), 'reset session stays invalidated');

    // 4. Non-admin authenticated user is rejected.
    [, $bobLogin] = cronjob_validate_http_get("$baseUrl/_test_login.php?id=2&username=bob", $bobCookies);
    assert_same('LOGGED_IN', trim($bobLogin), 'bob session established');
    [$status, $body] = cronjob_validate_http_get("$baseUrl/endpoints/cronjobs/cleanupresettokens.php", $bobCookies);
    assert_same('Unauthorized', trim($body), 'non-admin user is rejected');

    // 5. WALLOS_ADMIN_JOB works over HTTP without a browser session.
    [$status, $body] = cronjob_validate_http_get("$baseUrl/_test_admin_job.php", $anonCookies);
    assert_not_contains('Unauthorized', $body, 'WALLOS_ADMIN_JOB is allowed without session');
    assert_contains('password reset tokens', $body, 'WALLOS_ADMIN_JOB runs cronjob');

    // 6. CLI invocation works without a session.
    $cliOutput = [];
    $cliExit = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/endpoints/cronjobs/cleanupresettokens.php"), $cliOutput, $cliExit);
    assert_same(0, $cliExit, 'CLI invocation exits 0');
    assert_contains('password reset tokens', implode("\n", $cliOutput), 'CLI invocation runs cronjob');

    $db->close();
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
});
