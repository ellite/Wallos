<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- channel (query string or body): general, discord, email, gotify, mattermost, ntfy, push, pushover, pushplus, serverchan, telegram or webhook.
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
  telegram: enabled, bot_token, chat_id
  webhook: enabled, webhook_url, headers, payload, cancelation_payload, ignore_ssl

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
], 'channel');

require wallos_bridge_to('notifications/' . $handler);
