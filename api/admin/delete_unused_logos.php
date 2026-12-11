<?php
/*
This API Endpoint accepts POST requests only.
It receives the following parameters:
- api_key: the API key of the user (must be user ID 1 / admin).

It deletes the uploaded logos that nothing uses and returns:
- success: whether the request was successful (boolean).
- count: how many files were deleted (integer).
*/

require_once '../../includes/api_admin.php';
require_once '../../includes/unused_logos.php';

$uploadDir = '../../images/uploads/logos/';
$count = 0;
foreach (wallos_unused_logos($db, $uploadDir) as $file) {
    if (unlink($uploadDir . $file)) {
        $count++;
    }
}

echo json_encode(['success' => true, 'count' => $count]);
