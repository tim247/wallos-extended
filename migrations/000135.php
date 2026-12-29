<?php
// Upstream Wallos 000073: never hand out a deleted account's id again. The user table
// had a plain INTEGER PRIMARY KEY, so SQLite gave the highest id to the next account.
//
// AUTOINCREMENT cannot be added in place: the table is rebuilt from its own current
// definition, all or nothing in one transaction. Its indexes and triggers go with the
// old table and are created again.

$createSql = (string) $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");

if (stripos($createSql, 'AUTOINCREMENT') === false) {
    $newSql = preg_replace('/^\s*CREATE\s+TABLE\s+["`\[]?user["`\]]?\s*\(/i', 'CREATE TABLE user_autoincrement (', $createSql, 1, $renamed);
    $newSql = preg_replace('/\bid\s+INTEGER\s+PRIMARY\s+KEY\b/i', 'id INTEGER PRIMARY KEY AUTOINCREMENT', $newSql, 1, $keyed);
    if ($renamed !== 1 || $keyed !== 1) {
        throw new RuntimeException('Unexpected user table definition; cannot add AUTOINCREMENT.');
    }

    $dependents = [];
    $result = $db->query("SELECT sql FROM sqlite_master WHERE tbl_name = 'user' AND type IN ('index', 'trigger') AND sql IS NOT NULL");
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $dependents[] = $row['sql'];
    }

    $steps = array_merge(['BEGIN IMMEDIATE', $newSql, 'INSERT INTO user_autoincrement SELECT * FROM user', 'DROP TABLE user',
        'ALTER TABLE user_autoincrement RENAME TO user'], $dependents, ['COMMIT']);
    foreach ($steps as $step) {
        if (!$db->exec($step)) {
            $error = $db->lastErrorMsg();
            @$db->exec('ROLLBACK');
            throw new RuntimeException('Could not rebuild the user table, nothing was changed: ' . $error);
        }
    }
}
