<?php
// Expects $db to be set by the caller.
if (version_compare(SQLite3::version()['versionString'], '3.16.0', '<')) {
    throw new RuntimeException('Wallos requires SQLite 3.16.0 or newer. Upgrade SQLite before running migrations.');
}

$previousExceptions = $db->enableExceptions(true);
try {

    $migrationsDir = __DIR__ . '/../migrations/';

    $completedMigrations = [];

    $migrationTableExists = $db
        ->query("SELECT name FROM sqlite_master WHERE type='table' AND name='migrations'")
        ->fetchArray(SQLITE3_ASSOC) !== false;

    if ($migrationTableExists) {
        $migrationQuery = $db->query('SELECT migration FROM migrations');
        while ($row = $migrationQuery->fetchArray(SQLITE3_ASSOC)) {
            $completedMigrations[] = str_replace('../../', '', $row['migration']);
        }
    }

    $allMigrations = array_map(
        fn($path) => 'migrations/' . basename($path),
        glob($migrationsDir . '*.php') ?: []
    );

    $requiredMigrations = array_diff($allMigrations, $completedMigrations);

    if (count($requiredMigrations) === 0) {
        echo "No migrations to run.\n";
    }

    foreach ($requiredMigrations as $migration) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            require $migrationsDir . basename($migration);

            $stmt = $db->prepare('INSERT INTO migrations (migration) VALUES (:migration)');
            $stmt->bindValue(':migration', $migration, SQLITE3_TEXT);
            $stmt->execute();

            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw new RuntimeException('Migration ' . $migration . ' failed; changes rolled back.', 0, $error);
        }
        echo sprintf("Migration %s completed successfully.\n", $migration);
    }
} finally {
    // Restoring warning mode is deprecated on PHP 8.3+, but preserves callers.
    @$db->enableExceptions($previousExceptions);
}
