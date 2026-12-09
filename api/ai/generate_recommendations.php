<?php
/*
This API Endpoint accepts POST requests. It can take several minutes.

Returns: success, message and recommendations.
*/

require_once '../../includes/api_bridge.php';

set_time_limit(330);

require wallos_bridge_to('ai/generate_recommendations.php');
