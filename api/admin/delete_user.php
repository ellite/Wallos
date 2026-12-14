<?php
/*
This API Endpoint accepts POST requests with a JSON body. Administrator only.
- userId: the account to delete, with all its data. The administrator cannot be deleted.
- current_password: the administrator's password.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

wallos_api_require_post();
if ($userId !== 1) {
    wallos_api_respond(false, 'Unauthorized', ['message' => 'Only the administrator can manage users.']);
}
wallos_bridge_require_password($db, $userId, $apiBody);

require wallos_bridge_to('admin/deleteuser.php');
