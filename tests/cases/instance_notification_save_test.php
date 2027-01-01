<?php
/*
  Saving notification settings with an instance fallback.

  The instance Telegram bot, ntfy server, Gotify server and Pushover
  application are resolved by the test buttons and the cron senders, so an
  account can leave its own field empty. The save endpoints used to reject
  that empty field before resolving the instance value, which made the
  fallback impossible to switch to from the settings page.

  The rule for saving is the same as for sending, with one addition: the
  submitted empty value is stored as-is. Copying the instance value into the
  account row would freeze it there and hide later instance changes.
*/

wallos_test('every save endpoint resolves the instance fallback before rejecting an empty field', function () {
    $savers = [
        'endpoints/notifications/savetelegramnotifications.php' => 'wallos_telegram_bot_token(',
        'endpoints/notifications/saventfynotifications.php' => 'wallos_ntfy_settings(',
        'endpoints/notifications/savegotifynotifications.php' => 'wallos_gotify_server(',
        'endpoints/notifications/savepushovernotifications.php' => 'wallos_pushover_token(',
    ];

    foreach ($savers as $path => $resolver) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);

        assert_contains($resolver, $source, $path . ' resolves the instance fallback');
        assert_contains("require_once '../../includes/instance_config.php';", $source,
            $path . ' loads the instance configuration');
    }
});

wallos_test('saving stores the submitted empty field, not the instance value', function () {
    $stored = [
        'endpoints/notifications/savetelegramnotifications.php' => '$bot_token = $data["bot_token"] ?? "";',
        'endpoints/notifications/saventfynotifications.php' => '$host = $data["host"] ?? "";',
        'endpoints/notifications/savegotifynotifications.php' => '$url = $data["gotify_url"] ?? "";',
        'endpoints/notifications/savepushovernotifications.php' => '$token = $data["token"] ?? "";',
    ];

    foreach ($stored as $path => $line) {
        $source = file_get_contents(WALLOS_ROOT . '/' . $path);

        assert_contains($line, $source, $path . ' stores what the account submitted');
    }
});

wallos_test('saving Pushover settings only updates the account that saved them', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/notifications/savepushovernotifications.php');

    assert_contains('token = :token WHERE user_id = :userId', $source,
        'the update is scoped to the saving account');
});
