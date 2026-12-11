<?php
/*
This API Endpoint accepts POST requests with form data.
- api_key (form): the SerpAPI key to store; empty removes it. Because of this field,
  authenticate with the X-API-Key header or with api_key in the query string.

Returns: success and message.
*/

// The body's api_key is the third party's, see includes/api_bridge.php.
$apiKeyOutsideBodyOnly = true;
require_once '../../includes/api_bridge.php';

wallos_api_require_post();

require wallos_bridge_to('settings/google_search.php');
