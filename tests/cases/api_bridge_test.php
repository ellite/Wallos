<?php
/**
 * Starts the application from a throwaway copy with a fresh database. One server
 * per run, and one more for each set of environment variables asked for.
 * A variable set to null is removed from the server's environment instead
 * of inherited, so a case can isolate itself from the runner's variables.
 */
function wallos_http_app(array $env = [])
{
    static $apps = [];
    $kind = json_encode($env);
    if (isset($apps[$kind])) {
        return $apps[$kind];
    }

    $root = WALLOS_TEST_TMP . '/http-' . uniqid('', true);
    foreach (['api', 'endpoints', 'includes', 'libs', 'images'] as $directory) {
        $source = WALLOS_ROOT . '/' . $directory;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        mkdir("$root/$directory", 0700, true);
        foreach ($files as $file) {
            $relative = $directory . '/' . $files->getSubPathname();
            if (strpos($relative, 'images/uploads/logos/') === 0) {
                continue;
            }
            $file->isDir() ? @mkdir("$root/$relative", 0700, true) : copy($file->getPathname(), "$root/$relative");
        }
    }
    @mkdir("$root/images/uploads/logos/avatars", 0700, true);
    mkdir("$root/db", 0700, true);
    copy(wallos_test_database(), "$root/db/wallos.db");

    $db = new SQLite3("$root/db/wallos.db");
    $db->busyTimeout(5000);
    foreach ([1 => 'admin', 2 => 'bob'] as $id => $name) {
        wallos_test_create_user($db, $id, $name);
        $stmt = $db->prepare('UPDATE user SET api_key = :key, password = :password, language = \'en\', firstname = :first, lastname = \'\', avatar = \'images/avatars/0.svg\' WHERE id = :id');
        $stmt->bindValue(':key', "key-$name");
        $stmt->bindValue(':password', password_hash("secret-$name", PASSWORD_DEFAULT));
        $stmt->bindValue(':first', ucfirst($name));
        $stmt->bindValue(':id', $id);
        $stmt->execute();
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $processEnv = null;
    if ($env) {
        $processEnv = array_filter($env + getenv(), function ($value) {
            return $value !== null && $value !== false;
        });
    }
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', $root], [1 => ['file', "$root/server.log", 'a'], 2 => ['file', "$root/server.log", 'a']], $pipes, null, $processEnv);
    register_shutdown_function(fn() => proc_terminate($process));
    for ($i = 0; $i < 100 && !@fsockopen(...explode(':', $address)); $i++) {
        usleep(50000);
    }

    return $apps[$kind] = ['url' => "http://$address/", 'db' => $db, 'root' => $root];
}

/** @return array [decoded body, raw headers, status] */
function wallos_http_call($path, array $options = [])
{
    $app = wallos_http_app($options['env'] ?? []);
    $ch = curl_init($app['url'] . $path);
    $headers = $options['headers'] ?? [];
    if (isset($options['key'])) {
        $headers[] = 'X-API-Key: ' . $options['key'];
    }
    if (isset($options['json'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($options['json']));
        $headers[] = 'Content-Type: application/json';
    } elseif (isset($options['form'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $options['form']);
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
    $response = (string) curl_exec($ch);
    $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    return [json_decode(substr($response, $size), true), substr($response, 0, $size), curl_getinfo($ch, CURLINFO_RESPONSE_CODE)];
}

wallos_test('API bridge: needs a valid key and leaves no usable session behind', function () {
    $db = wallos_http_app()['db'];
    $path = 'api/notifications/set_notification_settings.php?channel=general';
    $body = ['days' => 5, 'period_summary_at_period_start' => 0];

    [$response] = wallos_http_call($path, ['json' => $body]);
    assert_same(false, $response['success'] ?? null, 'no key refused');
    [$response] = wallos_http_call($path, ['json' => $body, 'key' => 'wrong']);
    assert_same(false, $response['success'] ?? null, 'wrong key refused');

    [$response, $headers] = wallos_http_call($path, ['json' => $body, 'key' => 'key-bob']);
    assert_same(true, $response['success'] ?? null, 'saved with a key');
    assert_same(5, $db->querySingle('SELECT days FROM notification_settings WHERE user_id = 2'), 'for the key owner');

    // Whatever cookie came back must not open the web endpoints.
    preg_match_all('/^Set-Cookie: ([^;]+)/mi', $headers, $cookies);
    $cookieHeader = $cookies[1] ? ['Cookie: ' . implode('; ', $cookies[1])] : [];
    [, , $status] = wallos_http_call('endpoints/notifications/savenotificationsettings.php', ['json' => $body, 'headers' => $cookieHeader]);
    assert_true(in_array($status, [401, 403], true), 'web endpoint still refuses (' . $status . ')');

    // A session id the client already had must not become signed in either.
    wallos_http_call($path, ['json' => $body, 'key' => 'key-bob', 'headers' => ['Cookie: PHPSESSID=fixedsessionid123']]);
    [, , $status] = wallos_http_call('endpoints/payments/search.php?search=x', ['headers' => ['Cookie: PHPSESSID=fixedsessionid123']]);
    assert_same(401, $status, 'chosen session id is not signed in');
});

wallos_test('API notification settings save, read back masked, and refuse the mask', function () {
    $db = wallos_http_app()['db'];
    $save = 'api/notifications/set_notification_settings.php?channel=pushplus';

    [$response] = wallos_http_call($save, ['json' => ['api_key' => 'key-bob', 'enabled' => 1, 'token' => 'tok-1']]);
    assert_same(true, $response['success'] ?? null, 'saved with the key in the body');
    [$response] = wallos_http_call('api/notifications/get_notification_settings.php?api_key=key-bob');
    assert_same('********', $response['notification_settings']['pushplus_notifications']['token'] ?? null, 'token masked');
    [$response] = wallos_http_call($save, ['json' => ['enabled' => 0, 'token' => '********'], 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'mask refused');
    assert_same('tok-1', $db->querySingle('SELECT token FROM pushplus_notifications WHERE user_id = 2'), 'secret intact');
    [$response] = wallos_http_call('api/notifications/set_notification_settings.php?channel=nope', ['json' => [], 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'unknown channel refused');
    [$response] = wallos_http_call('api/notifications/test_notification.php?channel=discord', ['json' => ['url' => ''], 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'test runs the web validation');
});

wallos_test('API profile changes are partial, and email or password need the current password', function () {
    $db = wallos_http_app()['db'];
    $user = fn($column) => $db->querySingle("SELECT $column FROM user WHERE id = 2");
    $save = fn($fields) => wallos_http_call('api/users/set_profile.php', ['form' => $fields, 'key' => 'key-bob'])[0];

    assert_same(true, $save(['firstname' => 'Robert <b>'])['success'] ?? null, 'partial change');
    assert_same('Robert &lt;b&gt;', $user('firstname'), 'escaped');
    assert_same('bob@example.com', $user('email'), 'others untouched');

    assert_same(false, $save(['email' => 'evil@example.com'])['success'] ?? null, 'email needs password');
    assert_same(false, $save(['password' => 'x1234567', 'confirm_password' => 'x1234567', 'current_password' => 'no'])['success'] ?? null, 'wrong password');
    assert_same('bob@example.com', $user('email'), 'unchanged');
    assert_same(false, $save(['language' => '../en'])['success'] ?? null, 'unknown language');
    assert_same(false, $save(['main_currency' => (string) wallos_test_currency_id(1, 0)])['success'] ?? null, 'foreign currency');

    assert_same(true, $save(['email' => 'new@example.com', 'current_password' => 'secret-bob'])['success'] ?? null, 'email with password');
    assert_same('new@example.com', $user('email'), 'changed');
    $response = $save(['password' => 'fresh-pass-1', 'confirm_password' => 'fresh-pass-1', 'current_password' => 'secret-bob']);
    assert_same(true, $response['success'] ?? null, 'password changed');
    assert_true(password_verify('fresh-pass-1', $user('password')), 'new hash stored');
    $db->exec("UPDATE user SET password = '" . SQLite3::escapeString(password_hash('secret-bob', PASSWORD_DEFAULT)) . "' WHERE id = 2");

    [$response] = wallos_http_call('api/users/get_avatars.php?api_key=key-bob');
    assert_same(true, $response['success'] ?? null, 'avatars listed');
    [$response] = wallos_http_call('api/users/delete_avatar.php', ['json' => ['avatar' => '../../index.php'], 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'cannot delete what is not yours');
});

wallos_test('API payment method sorting is limited to your own, and searches run signed in', function () {
    $db = wallos_http_app()['db'];
    $db->exec("INSERT INTO payment_methods (id, name, icon, \"order\", user_id) VALUES (700, 'A', '', 1, 2), (701, 'B', '', 2, 2), (702, 'C', '', 9, 1)");

    [$response] = wallos_http_call('api/payment_methods/sort_payment_methods.php', ['form' => 'paymentMethodIds[]=701&paymentMethodIds[]=700&paymentMethodIds[]=702', 'key' => 'key-bob']);
    assert_same(true, $response['success'] ?? null, 'sorted');
    assert_same(1, $db->querySingle('SELECT "order" FROM payment_methods WHERE id = 701'), 'new order');
    assert_same(9, $db->querySingle('SELECT "order" FROM payment_methods WHERE id = 702'), 'another account untouched');

    // Without a search term nothing leaves the server; reaching this answer
    // means the handler accepted the key in place of a session.
    [$response, , $status] = wallos_http_call('api/logos/search_logos.php?source=google&search=', ['key' => 'key-bob']);
    assert_same('Invalid request.', $response['error'] ?? null, 'search handler reached');
    [, , $status] = wallos_http_call('api/payment_methods/search_icons.php');
    assert_same(200, $status, 'answers');
    [$response] = wallos_http_call('api/logos/search_logos.php?search=x');
    assert_same(false, $response['success'] ?? null, 'no key, no search');
});

wallos_test('API logo search names its sources the way the web search does', function () {
    $db = wallos_http_app()['db'];

    // An empty term is turned down before anything leaves the server.
    foreach (['icons', 'selfhst', 'dashboardicons', 'google'] as $source) {
        [$response] = wallos_http_call("api/logos/search_logos.php?source=$source&search=", ['key' => 'key-bob']);
        assert_same('Invalid request.', $response['error'] ?? null, "$source reaches its handler");
    }
    [$response] = wallos_http_call('api/logos/search_logos.php?source=nope&search=', ['key' => 'key-bob']);
    assert_same('Invalid parameter', $response['title'] ?? null, 'unknown source');

    [$response] = wallos_http_call('api/logos/get_search_settings.php', ['key' => 'key-bob']);
    assert_same(false, $response['google_configured'] ?? null, 'no key stored');
    $db->exec("INSERT INTO google_search (api_key, user_id) VALUES ('serp-secret', 2)");
    [$response] = wallos_http_call('api/logos/get_search_settings.php', ['key' => 'key-bob']);
    assert_same(true, $response['google_configured'] ?? null, 'key stored');
    assert_same(false, str_contains(json_encode($response), 'serp-secret'), 'the key is not given out');
    $db->exec('DELETE FROM google_search WHERE user_id = 2');
});

wallos_test('API category sorting keeps the first place free and is limited to your own', function () {
    $db = wallos_http_app()['db'];
    $db->exec("INSERT INTO categories (id, name, \"order\", user_id) VALUES (710, 'A', 2, 2), (711, 'B', 3, 2), (712, 'C', 9, 1)");

    [$response] = wallos_http_call('api/categories/set_categories.php', ['form' => ['action' => 'sort', 'ids' => '711,710,712', 'api_key' => 'key-bob']]);
    assert_same(true, $response['success'] ?? null, 'sorted: ' . ($response['message'] ?? 'no response'));
    assert_same(2, $db->querySingle('SELECT "order" FROM categories WHERE id = 711'), 'after "No category"');
    assert_same(3, $db->querySingle('SELECT "order" FROM categories WHERE id = 710'), 'in the order sent');
    assert_same(9, $db->querySingle('SELECT "order" FROM categories WHERE id = 712'), 'another account untouched');
});

wallos_test('API AI settings save through the web validation and read back masked', function () {
    $db = wallos_http_app()['db'];
    $body = ['ai_enabled' => false, 'ai_run_schedule' => 'manual', 'active_provider' => 0,
        'providers' => [['id' => 0, 'ai_type' => 'chatgpt', 'api_key' => 'sk-test', 'model' => 'm']]];
    [$response] = wallos_http_call('api/ai/set_ai_settings.php', ['json' => $body, 'key' => 'key-bob']);
    assert_same(true, $response['success'] ?? null, 'saved: ' . ($response['message'] ?? 'no response'));

    [$response] = wallos_http_call('api/ai/get_ai.php?api_key=key-bob');
    assert_same('********', $response['providers'][0]['api_key'] ?? null, 'provider key masked');

    $db->exec("INSERT INTO ai_recommendations (id, user_id, type, title, description) VALUES (800, 1, 't', 'admin only', 'd'), (801, 2, 't', 'bob', 'd')");
    foreach ([800 => false, 801 => true] as $id => $expected) {
        [$response] = wallos_http_call('api/ai/delete_recommendation.php', ['json' => ['id' => $id], 'key' => 'key-bob']);
        assert_same($expected, $response['success'] ?? null, "delete $id");
    }

    // The provider key is in the body, so it must never be taken for the Wallos
    // key: the endpoint would then send that key to the provider.
    [$response] = wallos_http_call('api/ai/get_models.php', ['json' => ['type' => 'nope', 'api_key' => 'key-bob']]);
    assert_same('Missing API key', $response['title'] ?? null, 'body key does not authenticate get_models');
    [$response] = wallos_http_call('api/logos/set_google_search_key.php', ['form' => ['api_key' => 'key-bob']]);
    assert_same('Missing API key', $response['title'] ?? null, 'nor the search key endpoint');
    [$response] = wallos_http_call('api/ai/get_models.php', ['json' => ['type' => 'nope', 'api_key' => 'sk'], 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'web validation applies');
});

wallos_test('API 2FA needs the password to turn on or off', function () {
    $db = wallos_http_app()['db'];
    $call = fn($body) => wallos_http_call('api/users/set_totp.php', ['json' => $body, 'key' => 'key-bob'])[0];
    $enabled = fn() => (int) $db->querySingle('SELECT totp_enabled FROM user WHERE id = 2');

    $generated = $call(['action' => 'generate']);
    assert_contains('otpauth://totp/Wallos:bob', $generated['qrCodeUrl'] ?? '', 'secret offered for the key owner');

    // The current code, computed the way RFC 6238 does.
    $bits = '';
    foreach (str_split($generated['secret'] ?? '') as $char) {
        $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
    }
    $key = implode('', array_map(fn($byte) => chr(bindec($byte)), str_split(substr($bits, 0, 160), 8)));
    $hash = hash_hmac('sha1', pack('J', intdiv(time(), 30)), $key, true);
    $offset = ord($hash[19]) & 0xf;
    $code = str_pad((string) ((unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);

    $verify = ['action' => 'verify', 'totpSecret' => $generated['secret'], 'totpCode' => $code];
    assert_same(false, $call($verify)['success'] ?? null, 'no password, no 2FA');
    assert_same(0, $enabled(), 'still off');
    $response = $call($verify + ['current_password' => 'secret-bob']);
    assert_same(true, $response['success'] ?? null, 'turned on: ' . ($response['message'] ?? 'no response'));
    assert_same(1, $enabled(), 'on');

    $disable = ['action' => 'disable', 'totpCode' => $response['backupCodes'][0] ?? ''];
    assert_same(false, $call($disable)['success'] ?? null, 'a backup code alone is not enough');
    assert_same(true, $call($disable + ['current_password' => 'secret-bob'])['success'] ?? null, 'turned off');
    assert_same(0, $enabled(), 'off');
});

wallos_test('API user management is for the administrator, with their password', function () {
    $db = wallos_http_app()['db'];
    $count = fn() => $db->querySingle('SELECT COUNT(*) FROM user');
    $new = ['username' => 'carol', 'email' => 'carol@example.com', 'password' => 'carol-pass-1'];
    $add = fn($key, $extra) => wallos_http_call('api/admin/add_user.php', ['json' => $new + $extra, 'key' => $key])[0];

    assert_same(false, $add('key-bob', ['current_password' => 'secret-bob'])['success'] ?? null, 'not an administrator');
    assert_same(false, $add('key-admin', [])['success'] ?? null, 'password required');
    assert_same(2, $count(), 'nothing created');
    $response = $add('key-admin', ['current_password' => 'secret-admin']);
    assert_same(true, $response['success'] ?? null, 'created: ' . ($response['message'] ?? 'no response'));

    [$response] = wallos_http_call('api/admin/get_users.php?api_key=key-admin');
    assert_same(['admin', 'bob', 'carol'], array_column($response['users'] ?? [], 'username'), 'listed');
    [$response] = wallos_http_call('api/admin/get_users.php?api_key=key-bob');
    assert_same(false, $response['success'] ?? null, 'list is administrator only');

    $id = $db->querySingle("SELECT id FROM user WHERE username = 'carol'");
    $delete = fn($extra) => wallos_http_call('api/admin/delete_user.php', ['json' => ['userId' => $id] + $extra, 'key' => 'key-admin'])[0];
    assert_same(false, $delete([])['success'] ?? null, 'delete needs the password');
    assert_same(true, $delete(['current_password' => 'secret-admin'])['success'] ?? null, 'deleted');
    assert_same(2, $count(), 'gone');
});

wallos_test('API: a notification channel can be switched without sending its secrets again', function () {
    $db = wallos_http_app()['db'];
    $path = 'api/notifications/set_notification_settings.php';
    $switch = ['channel' => 'telegram', 'enabled' => 0];

    [$response] = wallos_http_call($path, ['json' => $switch, 'key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'nothing saved yet');

    $db->exec("INSERT INTO telegram_notifications (enabled, bot_token, chat_id, user_id) VALUES (1, 'token-bob', '7', 2)");
    [$response] = wallos_http_call($path, ['json' => $switch, 'key' => 'key-bob']);
    assert_same(true, $response['success'] ?? null, 'switched');
    assert_same(0, $db->querySingle('SELECT enabled FROM telegram_notifications WHERE user_id = 2'), 'off');
    assert_same('token-bob', $db->querySingle('SELECT bot_token FROM telegram_notifications WHERE user_id = 2'), 'secret kept');
});

wallos_test('API admin settings: masked secrets survive a round trip, instance services save, others are refused', function () {
    $app = wallos_http_app();
    $set = fn($form, $key = 'key-admin') => wallos_http_call('api/admin/set_admin_settings.php', ['form' => ['api_key' => $key] + $form])[0];
    $stored = fn($column) => $app['db']->querySingle("SELECT $column FROM admin WHERE id = 1");

    assert_true($set(['smtp_password' => 'hunter2', 'telegram_bot_token' => '123:abc', 'gotify_server' => 'https://gotify.example'])['success'], 'the admin saves');
    [$read] = wallos_http_call('api/admin/get_admin_settings.php?api_key=key-admin');
    assert_same('********', $read['admin_settings']['smtp_password'], 'the password reads masked');
    assert_same('********', $read['admin_settings']['telegram_bot_token'], 'so does the bot token');
    assert_same('https://gotify.example', $read['admin_settings']['gotify_server'], 'the instance server was saved');
    assert_true(isset($read['current_version'], $read['unused_logos']), 'version and unused logos are reported');

    assert_true($set(['smtp_password' => '********', 'telegram_bot_token' => '********'])['success'], 'sending the mask back succeeds');
    assert_same('hunter2', $stored('smtp_password'), 'and keeps the password');
    assert_same('123:abc', $stored('telegram_bot_token'), 'and the token');
    assert_true(!$set(['gotify_server' => 'gotify.example'])['success'], 'a server without a scheme is refused');
    assert_true(!$set(['gotify_server' => 'https://other.example'], 'key-bob')['success'], 'another account cannot');
    assert_same('https://gotify.example', $stored('gotify_server'), 'and changed nothing');
});

wallos_test('API admin maintenance is for the administrator: jobs, unused logos and the mail test', function () {
    $app = wallos_http_app();
    $post = fn($path, $form) => wallos_http_call($path, ['form' => $form])[0];

    $orphan = $app['root'] . '/images/uploads/logos/orphan.png';
    file_put_contents($orphan, 'x');
    foreach (['delete_unused_logos', 'run_job', 'test_smtp'] as $name) {
        assert_true(!$post("api/admin/$name.php", ['api_key' => 'key-bob', 'job' => 'storetotalyearlycost'])['success'], "$name refuses another account");
    }
    assert_true(file_exists($orphan), 'nothing was deleted for them');

    assert_true($post('api/admin/delete_unused_logos.php', ['api_key' => 'key-admin'])['count'] >= 1, 'the administrator deletes them');
    assert_true(!file_exists($orphan), 'the unused file is gone');

    $ran = $post('api/admin/run_job.php', ['api_key' => 'key-admin', 'job' => 'storetotalyearlycost']);
    assert_true($ran['success'], 'a job runs');
    assert_contains('yearly cost', $ran['output'], 'and returns what it printed');
    assert_true(!$post('api/admin/run_job.php', ['api_key' => 'key-admin', 'job' => '../db/migrate'])['success'], 'only listed jobs run');

    $mail = $post('api/admin/test_smtp.php', ['api_key' => 'key-admin', 'smtp_address' => '', 'smtp_port' => '']);
    assert_true(!$mail['success'], 'a test without a server says so');
});

wallos_test('API account extras: calendar token, new key, usage and login links', function () {
    $app = wallos_http_app();
    $db = $app['db'];

    [$first] = wallos_http_call('api/users/get_calendar_token.php', ['key' => 'key-bob']);
    assert_same(64, strlen($first['token'] ?? ''), 'token made');
    [$second] = wallos_http_call('api/users/get_calendar_token.php', ['key' => 'key-bob']);
    assert_same($first['token'], $second['token'] ?? null, 'and kept');

    foreach (['api/logos/get_search_usage.php', 'api/fixer/get_usage.php'] as $path) {
        [$response] = wallos_http_call($path, ['key' => 'key-bob']);
        assert_same(false, $response['success'] ?? null, "$path without a key to report on");
    }

    [$response] = wallos_http_call('api/users/login_options.php');
    assert_same(false, $response['password_reset'] ?? null, 'no mail server, no reset link');
    assert_true(is_bool($response['registration'] ?? null), 'says whether registration is open');

    [$response] = wallos_http_call('api/users/regenerate_api_key.php', ['json' => ['current_password' => 'secret-bob'], 'key' => 'key-bob']);
    $new = $response['apiKey'] ?? '';
    assert_same(64, strlen($new), 'new key: ' . ($response['message'] ?? 'no response'));
    assert_same($new, $db->querySingle('SELECT api_key FROM user WHERE id = 2'), 'stored for the key owner');
    [$response] = wallos_http_call('api/users/get_calendar_token.php', ['key' => 'key-bob']);
    assert_same(false, $response['success'] ?? null, 'the old key is finished');
    $db->exec("UPDATE user SET api_key = 'key-bob' WHERE id = 2");
});

wallos_test('API database backup and restore are for the administrator, with their password', function () {
    $root = wallos_http_app()['root'];
    @mkdir("$root/.tmp", 0700, true);
    $backup = fn($key, $form) => wallos_http_call('api/admin/backup.php', ['form' => $form, 'key' => $key]);

    [$response] = $backup('key-admin', []);
    assert_same(false, $response['success'] ?? null, 'password required');
    [$response] = $backup('key-bob', ['current_password' => 'secret-bob']);
    assert_same(false, $response['success'] ?? null, 'not an administrator');
    if (class_exists('ZipArchive')) {
        [, $headers] = $backup('key-admin', ['current_password' => 'secret-admin']);
        assert_contains('application/zip', $headers, 'a zip for the administrator');
    }

    // An archive with no database in it is turned down, so nothing is replaced.
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        $zip->open("$root/empty.zip", ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'x');
        $zip->close();
        $restore = fn($key, $form) => wallos_http_call('api/admin/restore.php',
            ['form' => $form + ['file' => new CURLFile("$root/empty.zip")], 'key' => $key])[0];
        assert_same(false, $restore('key-admin', [])['success'] ?? null, 'password required');
        assert_same(false, $restore('key-bob', ['current_password' => 'secret-bob'])['success'] ?? null, 'not an administrator');
        $response = $restore('key-admin', ['current_password' => 'secret-admin']);
        assert_contains('wallos.db', $response['message'] ?? '', 'reached the web restore');
    }
});

wallos_test('API account deletion needs the password and only deletes your own', function () {
    $db = wallos_http_app()['db'];
    wallos_test_create_user($db, 9, 'dave');
    $stmt = $db->prepare("UPDATE user SET api_key = 'key-dave', password = :password WHERE id = 9");
    $stmt->bindValue(':password', password_hash('secret-dave', PASSWORD_DEFAULT), SQLITE3_TEXT);
    $stmt->execute();
    $delete = fn($key, $body) => wallos_http_call('api/users/delete_account.php', ['json' => $body, 'key' => $key])[0];
    $exists = fn($id) => (int) $db->querySingle("SELECT COUNT(*) FROM user WHERE id = $id");

    assert_same(false, $delete('key-dave', ['userId' => 9])['success'] ?? null, 'password required');
    assert_same(false, $delete('key-dave', ['userId' => 2, 'current_password' => 'secret-dave'])['success'] ?? null, 'not another account');
    assert_same(false, $delete('key-admin', ['userId' => 1, 'current_password' => 'secret-admin'])['success'] ?? null, 'not the administrator');
    assert_same(1, $exists(2) * $exists(1) * $exists(9), 'all still there');
    $response = $delete('key-dave', ['userId' => 9, 'current_password' => 'secret-dave']);
    assert_same(true, $response['success'] ?? null, 'deleted: ' . ($response['message'] ?? 'no response'));
    assert_same(0, $exists(9), 'gone');
});

wallos_test('API settings can drop the custom colors again', function () {
    $db = wallos_http_app()['db'];
    $save = fn($fields) => wallos_http_call('api/settings/set_settings.php', ['form' => $fields + ['api_key' => 'key-bob']])[0];
    $rows = fn() => (int) $db->querySingle('SELECT COUNT(*) FROM custom_colors WHERE user_id = 2');

    $response = $save(['main_color' => '#112233', 'accent_color' => '#445566', 'hover_color' => '#778899']);
    assert_same(true, $response['success'] ?? null, 'saved: ' . ($response['message'] ?? 'no response'));
    assert_same(1, $rows(), 'stored');
    $response = $save(['reset_custom_colors' => '1', 'color_theme' => 'green']);
    assert_same(true, $response['success'] ?? null, 'reset: ' . ($response['message'] ?? 'no response'));
    assert_same(0, $rows(), 'gone');
});
