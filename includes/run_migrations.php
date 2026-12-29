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

    if (!function_exists('wallos_adopt_migration_records')) {
        require_once __DIR__ . '/migration_numbers.php';
    }
    $completedMigrations = wallos_adopt_migration_records($db, $completedMigrations);

    $allMigrations = array_map(
        fn($path) => 'migrations/' . basename($path),
        glob($migrationsDir . '*.php') ?: []
    );

    $requiredMigrations = array_diff($allMigrations, $completedMigrations);

    if (count($requiredMigrations) === 0) {
        echo "No migrations to run.\n";
    }

    if ($requiredMigrations) {
        // A page that runs this may still hold a query result with rows left (the user
        // count of checkuser.php, for one). It would lock tables that a migration drops.
        foreach (get_defined_vars() as $openResult) {
            if ($openResult instanceof SQLite3Result) {
                try {
                    $openResult->reset();
                } catch (Throwable) {
                    // Already finalized.
                }
            }
        }
        unset($openResult);
    }

    foreach ($requiredMigrations as $migration) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            // In a scope of its own: a query result left open by one migration would
            // otherwise lock the tables for the next one.
            (static function (SQLite3 $db, string $file): void {
                require $file;
            })($db, $migrationsDir . basename($migration));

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
