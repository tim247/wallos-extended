<?php
// Original Wallos 000077, without touching a renamed first category.

// "No category" (the account's oldest category) was kept when another category
// was picked, often as the primary one. Drop it wherever there is another.
// Where the owner gave that category a name of its own, it is a real one and stays.

if (!function_exists('wallos_no_category_id')) {
    require_once __DIR__ . '/../includes/default_names.php';
}

$noCategoryIds = [];
$users = $db->query('SELECT DISTINCT user_id FROM categories');
while ($row = $users->fetchArray(SQLITE3_ASSOC)) {
    $id = wallos_no_category_id($db, $row['user_id']);
    if ($id !== null) {
        $noCategoryIds[] = $id;
    }
}
$users->finalize();

if ($noCategoryIds !== []) {
    $list = implode(',', $noCategoryIds);
    $db->exec("DELETE FROM subscription_categories
               WHERE category_id IN ($list)
                 AND subscription_id IN (SELECT subscription_id FROM subscription_categories
                                         GROUP BY subscription_id HAVING COUNT(*) > 1)");

    // The primary category is the first of those that are left.
    $db->exec("UPDATE subscriptions SET category_id = (
                   SELECT category_id FROM subscription_categories
                   WHERE subscription_id = subscriptions.id ORDER BY rowid LIMIT 1)
               WHERE category_id IN ($list)
                 AND id IN (SELECT subscription_id FROM subscription_categories)");
}
