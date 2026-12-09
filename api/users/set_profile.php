<?php
/*
This API Endpoint accepts POST requests with form data (multipart for a picture).
Send only what should change:
- firstname, lastname, email, language, main_currency (currency ID)
- avatar: a value from get_avatars.php, or
- profile_pic: an image file to upload and use
- password and confirm_password to set a new password
- current_password: required to change the password or the email address

Returns: success, message and reload.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/i18n/languages.php';

wallos_api_require_post();

// The web form always sends every field, so the missing ones are filled in
// with what the account has now. Stored text is escaped; it is escaped again
// on save.
$current = $db->querySingle('SELECT firstname, lastname, email, avatar, main_currency, language FROM user WHERE id = ' . $userId, true);
foreach ($current as $field => $value) {
    $_POST[$field] ??= htmlspecialchars_decode((string) $value, ENT_QUOTES);
}
foreach (['firstname', 'lastname', 'email', 'avatar', 'main_currency', 'language'] as $field) {
    if (!is_string($_POST[$field])) {
        wallos_api_respond(false, 'Invalid parameter', ['message' => "Parameter \"$field\" must be text."]);
    }
}

if (!isset($languages[$_POST['language']])) {
    wallos_api_respond(false, 'Invalid language', ['message' => 'Unknown language code.']);
}
$stmt = $db->prepare('SELECT 1 FROM currencies WHERE id = :id AND user_id = :userId');
$stmt->bindValue(':id', (int) $_POST['main_currency'], SQLITE3_INTEGER);
$stmt->bindValue(':userId', $userId, SQLITE3_INTEGER);
if (!$stmt->execute()->fetchArray()) {
    wallos_api_respond(false, 'Invalid currency', ['message' => 'The currency does not exist or does not belong to you.']);
}

// With the address, a password reset takes over the account.
$newEmail = $_POST['email'] !== htmlspecialchars_decode((string) $current['email'], ENT_QUOTES);
if ($newEmail || !empty($_POST['password'])) {
    wallos_bridge_require_password($db, $userId, $_POST);
}

require wallos_bridge_to('user/save_user.php');
