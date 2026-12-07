<?php
/*
This API Endpoint accepts POST requests. Translates the category names with the configured AI provider.

Returns: success, message and translations.
*/

require_once '../../includes/api_bridge.php';

set_time_limit(330);

require wallos_bridge_to('ai/translate_categories.php');
