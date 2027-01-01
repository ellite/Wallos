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

// What the jobs print includes names and replies from other servers, and an
// administrator can open them in a browser. Nothing there may ever run.
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('X-Content-Type-Options: nosniff');
}

// WALLOS_ADMIN_JOB: the API has already checked the key is the administrator's.
if (php_sapi_name() !== 'cli' && !defined('WALLOS_ADMIN_JOB')) {
    require_once __DIR__ . '/../../includes/session_identity.php';
    if (!isset($db) || !($db instanceof SQLite3)) {
        require_once __DIR__ . '/../../includes/connect_endpoint_crontabs.php';
    }

    if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true) {
        if (!wallos_session_identity_is_current($db)) {
            wallos_reset_session();
            die("Unauthorized");
        }
        if ($userId !== 1) {
            die("Unauthorized");
        }
    } else {
        if (isset($_SESSION['loggedin'])) {
            wallos_reset_session();
        }
        die("Unauthorized");
    }
}

?>