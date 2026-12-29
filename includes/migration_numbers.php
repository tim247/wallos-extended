<?php
/*
  Wallos Extended had its own migrations 000047-000087 before the original used
  those numbers, so the original's are shipped under other ones. Which number an
  original migration has here is listed below; it follows no formula. A new
  original migration gets the next free number and a line in this list.
*/

/** Number in the original Wallos => number in Wallos Extended. */
function wallos_upstream_migration_numbers(): array
{
    $map = [69 => 131, 70 => 133, 71 => 137, 72 => 134, 73 => 135, 74 => 136, 75 => 138, 76 => 139, 77 => 140, 78 => 141];
    for ($n = 47; $n <= 68; $n++) {
        $map[$n] = $n + 54;
    }
    return $map;
}

/**
 * Makes the recorded migrations match the numbers used here.
 *
 * @param string[] $completed recorded names, such as migrations/000047.php
 * @return string[] the names that count as completed from now on
 */
function wallos_adopt_migration_records(SQLite3 $db, array $completed): array
{
    $hasTable = fn(string $name) => $db->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$name'") !== null;
    $name = fn(int $n) => sprintf('migrations/%06d.php', $n);

    if (!$hasTable('contracts')) {
        // A database of the original Wallos 5 or later: its records use the original numbers.
        if (!in_array($name(47), $completed, true)) {
            return $completed;
        }
        $map = wallos_upstream_migration_numbers();
        $adopted = [];
        foreach ($completed as $done) {
            $n = (int) basename($done, '.php');
            if ($n >= 47 && !isset($map[$n])) {
                throw new RuntimeException('This database comes from a newer version of the original Wallos (migration '
                    . $n . ') than this Wallos Extended knows. Update Wallos Extended first.');
            }
            $adopted[] = isset($map[$n]) ? $name($map[$n]) : $done;
        }
        wallos_replace_migration_records($db, $adopted);
        echo "Original Wallos database: migration numbers remapped.\n";
        return $adopted;
    }

    // Up to v5.11.2-ext.4 every original number was moved by 54. A database from
    // original 5.11.2 or later then had 000069-000078 recorded as 000123-000132,
    // which are extension migrations (vehicles, children ...) that never ran.
    if (in_array($name(123), $completed, true) && !$hasTable('vehicles')) {
        $skipped = array_map($name, array_diff(range(123, 132), [131]));
        $adopted = array_values(array_diff($completed, $skipped));
        wallos_replace_migration_records($db, $adopted);
        echo "Skipped extension migrations will be run now.\n";
        return $adopted;
    }

    return $completed;
}

function wallos_replace_migration_records(SQLite3 $db, array $names): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec('DELETE FROM migrations');
        $stmt = $db->prepare('INSERT INTO migrations (migration) VALUES (:migration)');
        foreach ($names as $migration) {
            $stmt->bindValue(':migration', $migration, SQLITE3_TEXT);
            $stmt->execute();
            $stmt->reset();
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
