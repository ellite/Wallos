<?php
/*
This API Endpoint accepts POST requests only.

Replaces the account's API key; the one used for this request stops working.
Returns: success, message and apiKey, the new one.
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/demo_mode.php';
wallos_api_refuse_in_demo_mode();

wallos_api_require_post();

require wallos_bridge_to('user/regenerateapikey.php');
