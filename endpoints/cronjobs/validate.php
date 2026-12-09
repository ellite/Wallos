<?php

$secondsInMonth = 30 * 24 * 60 * 60;
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => $secondsInMonth,             
        'httponly' => true,          
        'samesite' => 'Lax'          
    ]);
    session_start();
}

$userId = 0;
if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
    $userId = $_SESSION['userId'];
}

// WALLOS_ADMIN_JOB: the API has already checked the key is the administrator's.
if (php_sapi_name() !== 'cli' && !defined('WALLOS_ADMIN_JOB')) {
    if ($userId !== 1) {
        die("Unauthorized");
    }
}

?>