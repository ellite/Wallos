<?php
/*
  SQLite writes db/wallos.db-journal beside the database during every change,
  with login tokens and account data in clear (GHSA-xm63-h555-wm8r). The web
  server must refuse the whole db/ directory, not only names ending in .db.
*/

wallos_test('the web server serves nothing from the database directory', function () {
    foreach (['nginx.conf', 'nginx.default.conf'] as $file) {
        $config = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_contains('location ^~ /db/ {', $config, "$file denies db/");
        assert_contains('location ~* \.(db|db-journal|db-wal|db-shm|sqlite|sqlite3)$ {', $config,
            "$file denies database files kept elsewhere");
    }
});
