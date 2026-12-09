<?php
/*
Returns: used, total and left, this month's SerpAPI searches; success is false
without a key or when SerpAPI does not answer.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('settings/google_search_usage.php');
