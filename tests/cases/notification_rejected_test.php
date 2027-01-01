<?php
/*
  A service that refuses a notification (bad token, unknown chat, deleted
  webhook) answers with an HTTP error and a body, so curl_exec() succeeds.
  The test buttons and the cron jobs must not call that "sent".

  The endpoints and jobs run from a throwaway copy of the source, against a
  local stand-in for every service. Nothing leaves the machine.
*/

function notification_rejected_copy($source, $target)
{
    mkdir($target, 0700, true);
    foreach (scandir($source) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (is_dir("$source/$entry")) {
            notification_rejected_copy("$source/$entry", "$target/$entry");
        } else {
            copy("$source/$entry", "$target/$entry");
        }
    }
}

function notification_rejected_server($root, $script = null)
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $command = [PHP_BINARY, '-S', $address, '-t', $root];
    if ($script !== null) {
        $command[] = $script;
    }

    $process = proc_open($command, [1 => ['file', "$root/server.log", 'a'], 2 => ['file', "$root/server.log", 'a']], $pipes);
    register_shutdown_function(function () use ($process) {
        proc_terminate($process);
    });

    for ($attempt = 0; $attempt < 100; $attempt++) {
        $connection = @stream_socket_client("tcp://$address", $errno, $errstr, 0.1);
        if ($connection !== false) {
            fclose($connection);
            break;
        }
        usleep(50000);
    }

    return "http://$address";
}

function notification_rejected_fixture()
{
    static $fixture = null;

    if ($fixture !== null) {
        return $fixture;
    }

    $root = WALLOS_TEST_TMP . '/notification-rejected-' . uniqid('', true);
    foreach (['endpoints/notifications', 'endpoints/cronjobs', 'includes', 'libs'] as $directory) {
        notification_rejected_copy(WALLOS_ROOT . "/$directory", "$root/$directory");
    }
    mkdir("$root/db", 0700, true);
    copy(wallos_test_database(), "$root/db/wallos.db");

    // The stand-in: "mode" says whether it accepts, and each service accepts
    // in its own way (Discord with 204, Mattermost with a plain "ok").
    file_put_contents("$root/service.php", <<<'PHP'
<?php
$mode = file_get_contents(__DIR__ . '/mode');
$service = explode('/', $_SERVER['REQUEST_URI'])[1];
if (ctype_digit($mode)) {
    http_response_code((int) $mode);
    echo '{"ok":false,"status":0,"message":"refused"}';
} elseif ($service === 'discord') {
    http_response_code(204);
} elseif ($service === 'mattermost') {
    header('Content-Type: text/plain');
    echo 'ok';
} else {
    echo '{"ok":true,"status":1,"id":1}';
}
PHP
    );
    $service = notification_rejected_server($root, "$root/service.php");

    // Telegram and Pushover have fixed addresses; point the copies at the stand-in.
    foreach (array_merge(glob("$root/endpoints/notifications/*.php"), glob("$root/endpoints/cronjobs/*.php")) as $file) {
        file_put_contents($file, str_replace(
            ['https://api.telegram.org', 'https://api.pushover.net'],
            ["$service/telegram", "$service/pushover"],
            file_get_contents($file)
        ));
    }

    $db = new SQLite3("$root/db/wallos.db");
    $db->busyTimeout(5000);
    wallos_test_create_user($db, 1, 'admin');
    $db->exec("UPDATE admin SET local_webhook_notifications_allowlist = '127.0.0.1'");
    $db->exec("INSERT INTO household (id, name, email, user_id) VALUES (900, 'Ana', 'ana@example.com', 1)");
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (900, 'Test', 1)");

    // Due tomorrow for the reminder job, to be cancelled today for the other one.
    $stmt = $db->prepare("INSERT INTO subscriptions (user_id, name, price, currency_id, next_payment, cancellation_date, cycle, frequency, payer_user_id, category_id, notify, notify_days_before, inactive, logo, notes, url)
        VALUES (1, 'Example', 10, :currency, :next, :today, 3, 1, 900, 900, 1, -1, 0, '', '', '')");
    $stmt->bindValue(':currency', wallos_test_currency_id(1, 0), SQLITE3_INTEGER);
    $stmt->bindValue(':next', date('Y-m-d', strtotime('+1 day')), SQLITE3_TEXT);
    $stmt->bindValue(':today', date('Y-m-d'), SQLITE3_TEXT);
    $stmt->execute();

    $db->exec("INSERT INTO discord_notifications (user_id, enabled, webhook_url, bot_username, bot_avatar_url) VALUES (1, 1, '$service/discord', '', '')");
    $db->exec("INSERT INTO gotify_notifications (user_id, enabled, url, token, ignore_ssl) VALUES (1, 1, '$service/gotify', 'token', 0)");
    $db->exec("INSERT INTO telegram_notifications (user_id, enabled, bot_token, chat_id) VALUES (1, 1, 'token', '1')");
    $db->exec("INSERT INTO mattermost_notifications (user_id, enabled, webhook_url, bot_username, bot_icon_emoji) VALUES (1, 1, '$service/mattermost', 'wallos', ':bell:')");
    $db->exec("INSERT INTO pushover_notifications (user_id, enabled, user_key, token) VALUES (1, 1, 'key', 'token')");
    $db->exec("INSERT INTO ntfy_notifications (user_id, enabled, host, topic, headers, ignore_ssl) VALUES (1, 1, '$service', 'ntfy', '', 0)");
    $db->close();

    file_put_contents("$root/_test_login.php", <<<'PHP'
<?php
require_once __DIR__ . '/includes/connect_endpoint_crontabs.php';
require_once __DIR__ . '/includes/session_identity.php';
session_start();
$_SESSION['loggedin'] = true;
$_SESSION['userId'] = 1;
$_SESSION['username'] = 'admin';
$_SESSION['csrf_token'] = 'test-token';
wallos_session_bind_credentials($db);
PHP
    );
    $app = notification_rejected_server($root);

    $ch = curl_init("$app/_test_login.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    preg_match('/^Set-Cookie: ([^;]+)/mi', (string) curl_exec($ch), $cookie);

    return $fixture = ['root' => $root, 'service' => $service, 'app' => $app, 'cookie' => $cookie[1] ?? ''];
}

/** Presses one "Test" button and returns the message it shows. */
function notification_rejected_button($channel, array $data)
{
    $fixture = notification_rejected_fixture();

    $ch = curl_init($fixture['app'] . "/endpoints/notifications/test{$channel}notifications.php");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'X-CSRF-Token: test-token']);
    curl_setopt($ch, CURLOPT_COOKIE, $fixture['cookie']);

    $response = json_decode((string) curl_exec($ch), true);

    return $response['message'] ?? null;
}

function notification_rejected_job($job)
{
    $fixture = notification_rejected_fixture();
    $process = proc_open([PHP_BINARY, "$job.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $fixture['root'] . '/endpoints/cronjobs');
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    return $output;
}

wallos_test('a test button reports failure when the service refuses the notification', function () {
    $fixture = notification_rejected_fixture();
    $service = $fixture['service'];
    require WALLOS_ROOT . '/includes/i18n/en.php';
    $failed = $i18n['notification_failed'];
    $sent = $i18n['notification_sent_successfuly'];

    $buttons = [
        'discord' => ['url' => "$service/discord", 'bot_username' => '', 'bot_avatar' => ''],
        'mattermost' => ['webhook_url' => "$service/mattermost", 'bot_username' => 'wallos', 'bot_icon_emoji' => ':bell:'],
        'ntfy' => ['host' => $service, 'topic' => 'ntfy', 'headers' => '', 'ignore_ssl' => 0],
        'pushover' => ['user_key' => 'key', 'token' => 'token'],
        'telegram' => ['bottoken' => 'token', 'chatid' => '1'],
    ];

    foreach ($buttons as $channel => $data) {
        foreach (['400', '401'] as $status) {
            file_put_contents($fixture['root'] . '/mode', $status);
            assert_same($failed, notification_rejected_button($channel, $data), "$channel answering $status");
        }

        file_put_contents($fixture['root'] . '/mode', 'ok');
        assert_same($sent, notification_rejected_button($channel, $data), "$channel accepting");
    }
});

wallos_test('the notification jobs do not print "sent" for a refused notification', function () {
    $fixture = notification_rejected_fixture();

    $jobs = [
        'sendnotifications' => ['Discord', 'Gotify', 'Telegram', 'Mattermost', 'Pushover', 'Ntfy'],
        'sendcancellationnotifications' => ['Discord', 'Gotify', 'Telegram', 'Pushover', 'Ntfy'],
    ];

    foreach ($jobs as $job => $channels) {
        file_put_contents($fixture['root'] . '/mode', '401');
        $output = notification_rejected_job($job);
        foreach ($channels as $channel) {
            assert_not_contains("$channel Notifications sent", $output, "$job, $channel refusing");
        }
        // One line per channel: a refusal does not stop the ones after it.
        assert_same(count($channels), preg_match_all('/(Error sending|API error)[^<]*401|API error: refused/', $output), "$job reports every refusal");

        file_put_contents($fixture['root'] . '/mode', 'ok');
        $output = notification_rejected_job($job);
        foreach ($channels as $channel) {
            assert_contains("$channel Notifications sent", $output, "$job, $channel accepting");
        }
    }
});
