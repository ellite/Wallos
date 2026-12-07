<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- avatar: the file name of one of your uploaded avatars (without the path). The one in use cannot be deleted.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('user/delete_avatar.php');
