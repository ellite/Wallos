<?php
/*
  The cron jobs can be opened in a browser by the administrator, and they print
  text that other users typed.
*/

wallos_test('cron pages refuse to run scripts and escape what users typed', function () {
    $dir = WALLOS_ROOT . '/endpoints/cronjobs/';
    assert_contains("Content-Security-Policy: default-src 'none'; sandbox", file_get_contents($dir . 'validate.php'), 'nothing on a cron page runs');

    foreach (glob($dir . 'send*.php') as $path) {
        $source = file_get_contents($path);
        $name = basename($path);
        assert_contains("require_once 'validate.php';", $source, "$name sends that header");
        assert_true(!preg_match('/echo [^;]*\. \$\w+\[\'(name|email)\'\]/', $source), "$name prints no name or address as it is");
    }
});
