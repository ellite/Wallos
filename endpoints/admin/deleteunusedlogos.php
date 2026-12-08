<?php

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/validate_endpoint_admin.php';
require_once '../../includes/unused_logos.php';

$uploadDir = '../../images/uploads/logos/';
$count = 0;
foreach (wallos_unused_logos($db, $uploadDir) as $file) {
    if (unlink($uploadDir . $file)) {
        $count++;
    }
}

echo json_encode([
    "success" => true,
    "message" => translate('success', $i18n),
    'count' => $count
]);
