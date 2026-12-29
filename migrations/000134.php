<?php
// Upstream Wallos 000072: does the account have a local password its owner knows?
// 1 = yes, 0 = created by single sign-on with a random one, NULL = older sign-on
// account, unknown: its password stays valid and is asked for like any other.

$column = $db->query("SELECT * FROM pragma_table_info('user') WHERE name='local_password_set'");
if ($column->fetchArray(SQLITE3_ASSOC) === false) {
    $db->exec("ALTER TABLE user ADD COLUMN local_password_set INTEGER DEFAULT 1 CHECK (local_password_set IN (0, 1))");
    $db->exec("UPDATE user SET local_password_set = NULL WHERE oidc_sub IS NOT NULL AND oidc_sub != ''");
}
