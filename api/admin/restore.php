<?php
/*
This API Endpoint accepts POST requests with multipart form data, from the administrator.
- current_password: required, because this replaces every account.
- file: a backup zip made by Wallos.

Returns: success and message. Accounts, passwords and API keys are the backup's
from then on.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

wallos_api_require_post();
wallos_bridge_require_password($db, $userId, $_POST);

require wallos_bridge_to('db/restore.php');
