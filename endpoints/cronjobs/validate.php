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

if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/../../includes/session_identity.php';
    if (!isset($db) || !($db instanceof SQLite3)) {
        require_once __DIR__ . '/../../includes/connect_endpoint_crontabs.php';
    }

    if (isset($_SESSION['loggedin']) && !wallos_session_identity_is_current($db)) {
        wallos_reset_session();
        $userId = 0;
    }
    if ($userId !== 1) {
        die("Unauthorized");
    }
}

?>