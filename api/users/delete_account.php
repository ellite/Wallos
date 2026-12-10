<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- userId: the id of the account the key belongs to.
- current_password: its password.

Deletes the account and everything in it. The administrator cannot be deleted.
Returns: success and message.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

wallos_api_require_post();
wallos_bridge_require_password($db, $userId, $apiBody);

require wallos_bridge_to('settings/deleteaccount.php');
