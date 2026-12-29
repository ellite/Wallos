<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- channel (query string or body): discord, email, gotify, mattermost, ntfy, push, pushover, pushplus, serverchan, telegram, webhook or wxpusher.
- the other fields are the settings to try, as for set_notification_settings.php.

Sends a test notification without saving anything. Returns: success and message.
*/

require_once '../../includes/api_bridge.php';

$handler = wallos_bridge_choice($_GET['channel'] ?? $apiBody['channel'] ?? null, [
    'discord' => 'testdiscordnotifications.php',
    'email' => 'testemailnotifications.php',
    'gotify' => 'testgotifynotifications.php',
    'mattermost' => 'testmattermostnotifications.php',
    'ntfy' => 'testntfynotifications.php',
    'push' => 'testpushnotifications.php',
    'pushover' => 'testpushovernotifications.php',
    'pushplus' => 'testpushplusnotifications.php',
    'serverchan' => 'testserverchannotifications.php',
    'telegram' => 'testtelegramnotifications.php',
    'webhook' => 'testwebhooknotifications.php',
    'wxpusher' => 'testwxpushernotifications.php',
], 'channel');

require wallos_bridge_to('notifications/' . $handler);
