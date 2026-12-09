<?php
/*
Returns: used and total requests of the APILayer plan, as noted at the last rate
update; success is false for other providers or before one.
*/

require_once '../../includes/api_bridge.php';

require wallos_bridge_to('settings/fixer_usage.php');
