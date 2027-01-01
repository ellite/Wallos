<?php
/*
  Saving notification settings with an instance fallback, through the real
  save endpoints.

  The instance Telegram bot, ntfy server, Gotify server and Pushover
  application are resolved by the test buttons and the cron senders, so an
  account can leave its own field empty. The save endpoints used to reject
  that empty field before resolving the instance value, which made the
  fallback impossible to switch to from the settings page.

  These cases drive the endpoints over HTTP for two accounts (the admin and
  bob, from the API bridge harness) and read the rows back, because the
  promises that matter are about what is persisted. They run against their
  own copy of the application and database, with every WALLOS_* instance
  variable removed from both the server and this process, so they neither
  disturb the shared HTTP application's rows and keys nor depend on the
  environment the suite was started with:

    - with no instance value, an empty field is still refused and nothing
      is written;
    - with one, an empty field saves, and the empty value itself is what
      is stored, so rotating the instance value later reaches the account
      instead of a copy frozen into its row;
    - a value of the account's own wins over the instance one, before and
      after a rotation;
    - one account saving never rewrites the other account's row (the
      Pushover update had no WHERE clause);
    - for ntfy and Gotify, the URL that gets SSRF-checked is the resolved
      one, so a private instance server is refused for an empty field and
      a private personal server is refused too, while a public personal
      server still saves when the instance one is private.
*/

require_once __DIR__ . '/api_bridge_test.php';
require_once WALLOS_ROOT . '/includes/instance_config.php';

function instance_save_channels()
{
    return [
        'telegram' => [
            'table' => 'telegram_notifications',
            'instance_column' => 'telegram_bot_token',
            'shared_column' => 'bot_token',
            'shared_field' => 'bot_token',
            'personal_column' => 'chat_id',
            'personal_field' => 'chat_id',
            'instance_value' => 'instance-bot-token',
            'rotated_value' => 'rotated-bot-token',
            'own_value' => 'bob-own-bot-token',
            'empty_bob' => ['enabled' => 1, 'bot_token' => '', 'chat_id' => '222'],
            'empty_admin' => ['enabled' => 1, 'bot_token' => '', 'chat_id' => '111'],
            'resolve' => function ($db, $stored) {
                return wallos_telegram_bot_token($db, $stored);
            },
        ],
        'pushover' => [
            'table' => 'pushover_notifications',
            'instance_column' => 'pushover_token',
            'shared_column' => 'token',
            'shared_field' => 'token',
            'personal_column' => 'user_key',
            'personal_field' => 'user_key',
            'instance_value' => 'instance-app-token',
            'rotated_value' => 'rotated-app-token',
            'own_value' => 'bob-own-app-token',
            'empty_bob' => ['enabled' => 1, 'user_key' => 'bob-user-key', 'token' => ''],
            'empty_admin' => ['enabled' => 1, 'user_key' => 'admin-user-key', 'token' => ''],
            'resolve' => function ($db, $stored) {
                return wallos_pushover_token($db, $stored);
            },
        ],
        'ntfy' => [
            'table' => 'ntfy_notifications',
            'instance_column' => 'ntfy_server',
            'shared_column' => 'host',
            'shared_field' => 'host',
            'personal_column' => 'topic',
            'personal_field' => 'topic',
            'instance_value' => 'https://8.8.8.8',
            'rotated_value' => 'https://1.1.1.1',
            'own_value' => 'https://8.8.4.4',
            'empty_bob' => ['enabled' => 1, 'host' => '', 'topic' => 'bob-topic', 'headers' => '', 'ignore_ssl' => 0],
            'empty_admin' => ['enabled' => 1, 'host' => '', 'topic' => 'admin-topic', 'headers' => '', 'ignore_ssl' => 0],
            'resolve' => function ($db, $stored) {
                return wallos_ntfy_settings($db, $stored, '')['host'];
            },
        ],
        'gotify' => [
            'table' => 'gotify_notifications',
            'instance_column' => 'gotify_server',
            'shared_column' => 'url',
            'shared_field' => 'gotify_url',
            'personal_column' => 'token',
            'personal_field' => 'token',
            'instance_value' => 'https://8.8.8.8',
            'rotated_value' => 'https://1.1.1.1',
            'own_value' => 'https://8.8.4.4',
            'empty_bob' => ['enabled' => 1, 'gotify_url' => '', 'token' => 'bob-gotify-token', 'ignore_ssl' => 0],
            'empty_admin' => ['enabled' => 1, 'gotify_url' => '', 'token' => 'admin-gotify-token', 'ignore_ssl' => 0],
            'resolve' => function ($db, $stored) {
                return wallos_gotify_server($db, $stored);
            },
        ],
    ];
}

/**
 * The WALLOS_* variables that can own an instance value, including the
 * _FILE forms. The environment wins over the database for these, so a
 * runner that happens to have them set would change what these cases
 * resolve no matter what the database says.
 */
function instance_save_env_names()
{
    $names = [];
    foreach (wallos_instance_config_variables() as $variable) {
        $names[] = $variable;
        $names[] = $variable . '_FILE';
    }

    return $names;
}

/**
 * Environment for this fixture's own application copy: every instance
 * variable unset. A distinct set also gives the harness a distinct
 * database, so resetting keys and deleting channel rows here cannot
 * touch the shared application's state.
 */
function instance_save_env()
{
    $env = [];
    foreach (instance_save_env_names() as $name) {
        $env[$name] = null;
    }

    return $env;
}

/**
 * Clears the instance variables in this process too, because the
 * resolve callbacks below read the environment directly. Returns what
 * was there, for teardown to put back exactly.
 */
function instance_save_clear_env()
{
    $saved = [];
    foreach (instance_save_env_names() as $name) {
        $saved[$name] = [
            'getenv' => getenv($name),
            'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
            'env_set' => array_key_exists($name, $_ENV),
            'server' => array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null,
            'server_set' => array_key_exists($name, $_SERVER),
        ];
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    return $saved;
}

function instance_save_restore_env($saved)
{
    foreach ($saved as $name => $value) {
        if ($value['getenv'] === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value['getenv']);
        }
        if ($value['env_set']) {
            $_ENV[$name] = $value['env'];
        } else {
            unset($_ENV[$name]);
        }
        if ($value['server_set']) {
            $_SERVER[$name] = $value['server'];
        } else {
            unset($_SERVER[$name]);
        }
    }
}

/**
 * Puts this fixture's own database into a known state: the two harness
 * accounts, no notification rows for either, no instance fallback and
 * no SSRF allowlist. Returns the database and the saved environment.
 */
function instance_save_setup()
{
    $savedEnv = instance_save_clear_env();
    $db = wallos_http_app(instance_save_env())['db'];

    $db->exec("UPDATE user SET api_key = 'key-admin' WHERE id = 1");
    $db->exec("UPDATE user SET api_key = 'key-bob' WHERE id = 2");
    foreach (instance_save_channels() as $channel) {
        $db->exec('DELETE FROM ' . $channel['table'] . ' WHERE user_id IN (1, 2)');
    }
    $db->exec("UPDATE admin SET telegram_bot_token = '', ntfy_server = '', ntfy_headers = '', "
        . "gotify_server = '', pushover_token = '', local_webhook_notifications_allowlist = '', "
        . 'allow_standard_users_local_webhooks = 0 WHERE id = 1');

    return [$db, $savedEnv];
}

function instance_save_teardown($db, $savedEnv)
{
    foreach (instance_save_channels() as $channel) {
        $db->exec('DELETE FROM ' . $channel['table'] . ' WHERE user_id IN (1, 2)');
    }
    instance_save_restore_env($savedEnv);
}

function instance_save_set_instance($db, $channel, $value)
{
    $stmt = $db->prepare('UPDATE admin SET ' . $channel['instance_column'] . ' = :value WHERE id = 1');
    $stmt->bindValue(':value', $value, SQLITE3_TEXT);
    $stmt->execute();
}

function instance_save_call($channelName, $key, $body)
{
    [$response] = wallos_http_call(
        'api/notifications/set_notification_settings.php?channel=' . $channelName,
        ['json' => $body, 'key' => $key, 'env' => instance_save_env()]
    );

    return $response;
}

function instance_save_row($db, $channel, $userId)
{
    $row = $db->querySingle(
        'SELECT * FROM ' . $channel['table'] . ' WHERE user_id = ' . (int) $userId,
        true
    );

    return is_array($row) && $row !== [] ? $row : null;
}

foreach (instance_save_channels() as $channelName => $channel) {
    wallos_test(
        "saving $channelName settings follows the instance fallback without freezing it",
        function () use ($channelName, $channel) {
            [$db, $savedEnv] = instance_save_setup();

            try {
                $shared = $channel['shared_column'];
                $personal = $channel['personal_column'];
                $bobPersonal = $channel['empty_bob'][$channel['personal_field']];
                $adminPersonal = $channel['empty_admin'][$channel['personal_field']];

                // No instance value: an empty field is refused, as before,
                // and no row appears.
                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(false, $response['success'] ?? null,
                    "$channelName: empty field with no instance fallback is refused");
                assert_same(null, instance_save_row($db, $channel, 2),
                    "$channelName: the refused save wrote no row for bob");

                // Instance value present: both accounts can save an empty
                // field, and the empty value is what is stored.
                instance_save_set_instance($db, $channel, $channel['instance_value']);

                $response = instance_save_call($channelName, 'key-admin', $channel['empty_admin']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: the admin saves an empty field against the instance value");
                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: bob saves an empty field against the instance value");

                $bobRow = instance_save_row($db, $channel, 2);
                $adminRow = instance_save_row($db, $channel, 1);
                assert_same('', $bobRow[$shared] ?? null,
                    "$channelName: bob's stored field is the submitted empty value, not a copy of the instance one");
                assert_same($bobPersonal, $bobRow[$personal] ?? null,
                    "$channelName: bob's personal field is stored");
                assert_same('', $adminRow[$shared] ?? null,
                    "$channelName: the admin's stored field is empty too");
                assert_same($adminPersonal, $adminRow[$personal] ?? null,
                    "$channelName: bob saving did not touch the admin's row");

                // Saving again takes the update path. It must still only
                // rewrite the saving account's row.
                $updated = $channel['empty_bob'];
                $updated[$channel['personal_field']] = 'bob-updated';
                $response = instance_save_call($channelName, 'key-bob', $updated);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: bob saves again, updating his row");
                assert_same('bob-updated', instance_save_row($db, $channel, 2)[$personal] ?? null,
                    "$channelName: the update landed on bob's row");
                assert_same($adminPersonal, instance_save_row($db, $channel, 1)[$personal] ?? null,
                    "$channelName: the update left the admin's row alone");

                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: bob saves his original personal field back");

                // Rotation: the instance value changes and the account that
                // stored an empty field follows it, because nothing was
                // copied into his row.
                instance_save_set_instance($db, $channel, $channel['rotated_value']);
                $stored = instance_save_row($db, $channel, 2)[$shared] ?? null;
                assert_same($channel['rotated_value'], ($channel['resolve'])($db, $stored),
                    "$channelName: after rotation the empty field resolves to the new instance value");

                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: saving empty still works after rotation");
                assert_same('', instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: and still stores empty, not the rotated value");

                // A value of the account's own wins, and keeps winning when
                // the instance value rotates back.
                $own = $channel['empty_bob'];
                $own[$channel['shared_field']] = $channel['own_value'];
                $response = instance_save_call($channelName, 'key-bob', $own);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: bob saves a value of his own");
                assert_same($channel['own_value'], instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: his own value is stored");

                instance_save_set_instance($db, $channel, $channel['instance_value']);
                assert_same($channel['own_value'],
                    ($channel['resolve'])($db, instance_save_row($db, $channel, 2)[$shared] ?? null),
                    "$channelName: his own value still wins over the instance one");
                assert_same($adminPersonal, instance_save_row($db, $channel, 1)[$personal] ?? null,
                    "$channelName: the admin's row survived all of bob's saves");

                // The fallback goes away: an empty field is refused again,
                // and the refusal does not clobber what either account has.
                instance_save_set_instance($db, $channel, '');
                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(false, $response['success'] ?? null,
                    "$channelName: empty field refused once the instance value is gone");
                assert_same($channel['own_value'], instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: bob's own value is still there after the refused save");

                $response = instance_save_call($channelName, 'key-admin', $channel['empty_admin']);
                assert_same(false, $response['success'] ?? null,
                    "$channelName: the admin's empty field is refused too");
                assert_same($adminPersonal, instance_save_row($db, $channel, 1)[$personal] ?? null,
                    "$channelName: and the admin's row is unchanged");
            } finally {
                instance_save_teardown($db, $savedEnv);
            }
        }
    );
}

foreach (['ntfy', 'gotify'] as $channelName) {
    $channel = instance_save_channels()[$channelName];

    wallos_test(
        "saving $channelName settings SSRF-checks the resolved server, instance or personal",
        function () use ($channelName, $channel) {
            [$db, $savedEnv] = instance_save_setup();

            try {
                $shared = $channel['shared_column'];

                instance_save_set_instance($db, $channel, $channel['instance_value']);
                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: empty field saves against the public instance server");
                $response = instance_save_call($channelName, 'key-admin', $channel['empty_admin']);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: the admin saves against it too");

                // The instance server moves to a private address. An empty
                // field now resolves there, so the save must be refused
                // rather than waved through because the field was empty.
                instance_save_set_instance($db, $channel, 'https://127.0.0.1');
                $response = instance_save_call($channelName, 'key-bob', $channel['empty_bob']);
                assert_same(false, $response['success'] ?? null,
                    "$channelName: empty field resolving to a private instance server is refused");
                assert_same('', instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: bob's row is unchanged by the refusal");

                // A public server of his own still saves: the check follows
                // the resolved address, not the instance one.
                $own = $channel['empty_bob'];
                $own[$channel['shared_field']] = $channel['own_value'];
                $response = instance_save_call($channelName, 'key-bob', $own);
                assert_same(true, $response['success'] ?? null,
                    "$channelName: a public personal server saves while the instance one is private");
                assert_same($channel['own_value'], instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: and his server is stored");

                // And a private personal server is refused even when the
                // instance server is public again.
                instance_save_set_instance($db, $channel, $channel['instance_value']);
                $private = $channel['empty_bob'];
                $private[$channel['shared_field']] = 'https://192.168.1.10';
                $response = instance_save_call($channelName, 'key-bob', $private);
                assert_same(false, $response['success'] ?? null,
                    "$channelName: a private personal server is refused");
                assert_same($channel['own_value'], instance_save_row($db, $channel, 2)[$shared] ?? null,
                    "$channelName: bob's public server survives the refused save");
                assert_same('', instance_save_row($db, $channel, 1)[$shared] ?? null,
                    "$channelName: the admin's row was never rewritten");
            } finally {
                instance_save_teardown($db, $savedEnv);
            }
        }
    );
}
