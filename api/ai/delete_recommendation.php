<?php
/*
This API Endpoint accepts POST requests with a JSON body.
- id: the recommendation ID.

Returns: success and message.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('ai/delete_recommendation.php');
