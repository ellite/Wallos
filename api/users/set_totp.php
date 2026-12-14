<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- action: generate, verify or disable
- generate returns secret and qrCodeUrl.
- verify (turns 2FA on): totpSecret, totpCode, current_password. Returns backupCodes.
- disable: totpCode (or a backup code), current_password.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

$handler = wallos_bridge_choice($apiBody['action'] ?? null, [
    'generate' => 'enable_totp.php',
    'verify' => 'enable_totp.php',
    'disable' => 'disable_totp.php',
], 'action');

// A key alone must not be able to lock the owner out, or remove their second factor.
if ($apiBody['action'] !== 'generate') {
    wallos_api_require_post();
    wallos_bridge_require_password($db, $userId, $apiBody);
}

require wallos_bridge_to('user/' . $handler);
