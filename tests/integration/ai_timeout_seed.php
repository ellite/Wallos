<?php
// This fixture must never modify a database through an HTTP request.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require '/var/www/html/tests/bootstrap.php';
copy(wallos_test_database(), '/var/www/html/db/wallos.db');
$db = new SQLite3('/var/www/html/db/wallos.db');
wallos_test_create_user($db, 1, 'agent');
$db->exec("INSERT INTO ai_settings (user_id, enabled, type, model, url)
    VALUES (1, 1, 'openai-compatible', 'slow-test', 'http://127.0.0.1:8099/v1')");
$db->exec("INSERT INTO subscriptions (id, user_id, name, price, currency_id, cycle, frequency, next_payment, inactive)
    VALUES (1, 1, 'Test subscription', 10, 1, 3, 1, '2027-01-01', 0)");
session_start();
$_SESSION['loggedin'] = true;
$_SESSION['username'] = 'agent';
$_SESSION['userId'] = 1;
$_SESSION['main_currency'] = 1;
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$auth = ['cookie'=>session_name().'='.session_id(), 'csrf'=>$_SESSION['csrf_token']];
$sessionFile = session_save_path() ?: sys_get_temp_dir();
$sessionFile .= '/sess_' . session_id();
session_write_close();
chown($sessionFile, 'www-data');
$db->close();
chown('/var/www/html/db/wallos.db', 'www-data');
echo json_encode($auth);
