<?php
// Original Wallos 000071.

// Keep existing credentials and settings, selecting the row used before migration.
// The columns can exist already: databases taken over from original Wallos 6.
if ($db->querySingle("SELECT COUNT(*) FROM pragma_table_info('ai_settings') WHERE name = 'selected'")) {
    return;
}
$db->exec("ALTER TABLE ai_settings ADD COLUMN selected INTEGER NOT NULL DEFAULT 0");
$db->exec("UPDATE ai_settings SET selected = 1 WHERE id IN (SELECT MIN(id) FROM ai_settings GROUP BY user_id)");
$db->exec("CREATE UNIQUE INDEX ai_settings_selected_user ON ai_settings(user_id) WHERE selected = 1");
