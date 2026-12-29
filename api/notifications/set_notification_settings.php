<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- channel (query string or body): general, discord, email, gotify, mattermost, ntfy, push, pushover, pushplus, serverchan, telegram, webhook or wxpusher.
- the other fields are the ones the settings page sends for that channel, all of them:
  general: days, period_summary_at_period_start
  discord: enabled, url, bot_username, bot_avatar
  email: enabled, smtpaddress, smtpport, encryption, smtpusername, smtppassword, fromemail, otheremails
  gotify: enabled, gotify_url, token, ignore_ssl
  mattermost: enabled, webhook_url, bot_username, bot_icon_emoji
  ntfy: enabled, host, topic, headers, ignore_ssl
  push: enabled
  pushover: enabled, user_key, token
  pushplus: enabled, token
  serverchan: enabled, sendkey
  wxpusher: enabled, spt (Simple Push Token, leave blank to keep the saved one)
  telegram: enabled, bot_token, chat_id
  webhook: enabled, webhook_url, headers, payload, cancelation_payload, ignore_ssl

To only switch a saved channel on or off, send just channel and enabled. The
stored settings, secrets included, stay as they are.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';

$handler = wallos_bridge_choice($_GET['channel'] ?? $apiBody['channel'] ?? null, [
    'discord' => 'savediscordnotifications.php',
    'email' => 'saveemailnotifications.php',
    'general' => 'savenotificationsettings.php',
    'gotify' => 'savegotifynotifications.php',
    'mattermost' => 'savemattermostnotifications.php',
    'ntfy' => 'saventfynotifications.php',
    'push' => 'savenotificationspush.php',
    'pushover' => 'savepushovernotifications.php',
    'pushplus' => 'savepushplusnotifications.php',
    'serverchan' => 'saveserverchannotifications.php',
    'telegram' => 'savetelegramnotifications.php',
    'webhook' => 'savewebhooknotifications.php',
    'wxpusher' => 'savewxpushernotifications.php',
], 'channel');

$channel = $_GET['channel'] ?? $apiBody['channel'];
$onlySwitch = isset($apiBody['enabled'])
    && !array_diff(array_keys($apiBody), ['api_key', 'apiKey', 'channel', 'enabled'])
    && !in_array($channel, ['general', 'push'], true);
if ($onlySwitch) {
    wallos_api_require_post();
    // The channel has passed wallos_bridge_choice(), so it names a table.
    $stmt = $db->prepare("UPDATE {$channel}_notifications SET enabled = :enabled WHERE user_id = :userId");
    $stmt->bindValue(':enabled', $apiBody['enabled'] ? 1 : 0, SQLITE3_INTEGER);
    $stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
    $stmt->execute();
    if ($db->changes() === 0) {
        wallos_api_respond(false, 'Not set up', ['message' => 'Save this channel\'s settings first.']);
    }
    wallos_api_respond(true, 'Saved', ['message' => 'Saved.']);
}

require wallos_bridge_to('notifications/' . $handler);
