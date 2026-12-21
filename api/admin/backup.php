<?php
/*
This API Endpoint accepts POST requests with form data, from the administrator.
- current_password: required, because the archive holds every account's password
  hash and keys, which an API key alone must not give away.

Returns the backup as a zip file, or success false and a message as JSON.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

wallos_api_require_post();
wallos_bridge_require_password($db, $userId, $_POST);

require wallos_bridge_to('db/backup.php');
