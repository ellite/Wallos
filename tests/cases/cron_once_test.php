<?php
/*
  Scheduled jobs run once. crond reads /etc/cron.d as well as root's crontab, so
  the job file must reach it through only one of the two.
*/

wallos_test('the image installs the scheduled jobs in one place only', function () {
    $dockerfile = file_get_contents(WALLOS_ROOT . '/Dockerfile');
    $startup = file_get_contents(WALLOS_ROOT . '/startup.sh');

    // Comments may name the directory, commands may not.
    $commands = preg_replace('/^\s*#.*$/m', '', $dockerfile . "\n" . $startup);
    assert_true(strpos($commands, '/etc/cron.d') === false, 'nothing is put where crond reads it by itself');
    assert_same(1, preg_match_all('/\bcrontab\s+\/\S+/', $commands), 'installed exactly once');
    assert_contains('COPY cronjobs /etc/wallos/cronjobs', $dockerfile, 'the image ships the file');
    assert_contains('crontab /etc/wallos/cronjobs', $startup, 'every start installs it');
});

wallos_test('the migration keeps one cost record per user and day, and can run twice', function () {
    $db = wallos_test_open_database();
    $db->exec('DELETE FROM total_yearly_cost');
    $db->exec("INSERT INTO total_yearly_cost (user_id, date, cost, currency) VALUES
        (1, '2026-11-30', 10, 1), (1, '2026-11-30', 11, 1), (2, '2026-11-30', 20, 1), (1, '2026-12-07', 12, 1)");

    require WALLOS_ROOT . '/migrations/000078.php';
    require WALLOS_ROOT . '/migrations/000078.php';

    assert_same(3, $db->querySingle('SELECT COUNT(*) FROM total_yearly_cost'), 'only the double is removed');
    assert_same(11.0, $db->querySingle("SELECT cost FROM total_yearly_cost WHERE user_id = 1 AND date = '2026-11-30'"), 'the later one stays');

    $db->close();
});
