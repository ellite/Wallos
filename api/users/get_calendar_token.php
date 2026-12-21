<?php
/*
Returns: token, which reads the account's calendar feed and nothing else:
api/subscriptions/get_ical_feed.php?token=...
*/

require_once '../../includes/api_bridge.php';
require_once '../../includes/ical_token.php';

echo json_encode(['success' => true, 'token' => wallos_ical_token($db, $userId)]);
