<?php
wallos_test('failed migrations roll back schema and tracking and can be retried (#921)', function () {
    $root = WALLOS_TEST_TMP . '/migration-' . bin2hex(random_bytes(5));
    mkdir($root . '/includes', 0700, true);
    mkdir($root . '/migrations');
    copy(WALLOS_ROOT . '/includes/run_migrations.php', $root . '/includes/run_migrations.php');
    copy(WALLOS_ROOT . '/migrations/000001.php', $root . '/migrations/000001.php');
    $fixtureMigration = $root . '/migrations/000002.php';
    file_put_contents($fixtureMigration, '<?php $db->exec("CREATE TABLE example (id INTEGER)"); $db->exec("INVALID SQL");');
    $db = new SQLite3(':memory:');
    ob_start();
    try {
        try {
            include $root . '/includes/run_migrations.php';
            assert_true(false, 'migration must stop on an SQL failure');
        } catch (RuntimeException $error) {
            assert_contains('rolled back', $error->getMessage(), 'actionable failure');
        }
        assert_same(0, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name='example'"), 'schema rolled back');
        assert_same(1, $db->querySingle('SELECT COUNT(*) FROM migrations'), 'failure is not recorded as complete');
        file_put_contents($fixtureMigration, '<?php $db->exec("CREATE TABLE example (id INTEGER)");');
        include $root . '/includes/run_migrations.php';
        assert_same(1, $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name='example'"), 'retry applies schema');
        assert_same(2, $db->querySingle('SELECT COUNT(*) FROM migrations'), 'retry recorded once');
        include $root . '/includes/run_migrations.php';
        assert_same(2, $db->querySingle('SELECT COUNT(*) FROM migrations'), 'completed migrations not rerun');
    } finally {
        ob_end_clean();
        $db->close();
        foreach (glob($root . '/migrations/*') as $file) { unlink($file); }
        unlink($root . '/includes/run_migrations.php');
        rmdir($root . '/migrations'); rmdir($root . '/includes'); rmdir($root);
    }
});
