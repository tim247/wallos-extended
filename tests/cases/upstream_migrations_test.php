<?php
/*
  Databases of the original Wallos, and those an earlier release took over
  wrongly, end up with the same schema as a new installation.
*/

require_once WALLOS_ROOT . '/includes/default_names.php';
if (!function_exists('wallos_upstream_migration_numbers')) {
    require_once WALLOS_ROOT . '/includes/migration_numbers.php';
}

/** A copy of the app's migrations, optionally under the numbers the original uses. */
function upstream_migrations_folder(?int $originalUpTo = null): string
{
    $root = WALLOS_TEST_TMP . '/upstream-' . bin2hex(random_bytes(5));
    mkdir($root . '/includes', 0700, true);
    mkdir($root . '/migrations');
    mkdir($root . '/includes/i18n');
    foreach (['', 'i18n/'] as $folder) {
        foreach (glob(WALLOS_ROOT . '/includes/' . $folder . '*.php') as $file) {
            copy($file, $root . '/includes/' . $folder . basename($file));
        }
    }
    $map = wallos_upstream_migration_numbers();
    foreach (glob(WALLOS_ROOT . '/migrations/*.php') as $file) {
        $n = (int) basename($file, '.php');
        if ($originalUpTo !== null && $n >= 47) {
            $n = array_search($n, $map, true);
            if ($n === false || $n > $originalUpTo) {
                continue;
            }
        }
        copy($file, sprintf('%s/migrations/%06d.php', $root, $n));
    }
    return $root;
}

/** In a process of its own: the helpers migrations load exist once per process. */
function upstream_migrations_run(SQLite3 $db, string $root): string
{
    $file = $db->querySingle("SELECT file FROM pragma_database_list WHERE name = 'main'");
    $code = '$db = new SQLite3($argv[1]); $db->busyTimeout(5000); include $argv[2];';
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' -- '
        . escapeshellarg($file) . ' ' . escapeshellarg($root . '/includes/run_migrations.php') . ' 2>&1');
}

function upstream_migrations_remove(string $root): void
{
    foreach (['includes/i18n', 'includes', 'migrations'] as $folder) {
        array_map('unlink', glob("$root/$folder/*.php"));
        rmdir("$root/$folder");
    }
    rmdir($root);
}

function upstream_migrations_schema(SQLite3 $db): array
{
    $schema = [];
    $objects = $db->query("SELECT type, name FROM sqlite_master WHERE name NOT LIKE 'sqlite%'");
    while ($object = $objects->fetchArray(SQLITE3_ASSOC)) {
        $columns = [];
        if ($object['type'] === 'table') {
            $info = $db->query("PRAGMA table_info('" . $object['name'] . "')");
            while ($column = $info->fetchArray(SQLITE3_ASSOC)) {
                $columns[] = $column['name'];
            }
            sort($columns);
        }
        $schema[$object['type'] . ' ' . $object['name']] = $columns;
    }
    ksort($schema);
    return $schema;
}

/** An empty database file, removed with the other test databases. */
function upstream_migrations_file(): SQLite3
{
    return new SQLite3(WALLOS_TEST_TMP . '/case-' . bin2hex(random_bytes(8)) . '.db');
}

/** The first tables, as createdatabase.php makes them. */
function upstream_migrations_empty_database(): SQLite3
{
    $folder = WALLOS_TEST_TMP . '/empty-' . bin2hex(random_bytes(5));
    mkdir($folder . '/endpoints/cronjobs', 0700, true);
    mkdir($folder . '/db');
    copy(WALLOS_ROOT . '/endpoints/cronjobs/createdatabase.php', $folder . '/endpoints/cronjobs/createdatabase.php');
    shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($folder . '/endpoints/cronjobs/createdatabase.php') . ' 2>&1');
    $db = upstream_migrations_file();
    $file = new SQLite3($folder . '/db/wallos.db');
    $file->backup($db);
    $file->close();
    array_map('unlink', glob($folder . '/db/*'));
    unlink($folder . '/endpoints/cronjobs/createdatabase.php');
    rmdir($folder . '/endpoints/cronjobs'); rmdir($folder . '/endpoints'); rmdir($folder . '/db'); rmdir($folder);
    return $db;
}

wallos_test('every migration number the original shares is listed, and none is used twice', function () {
    $map = wallos_upstream_migration_numbers();
    assert_same(count($map), count(array_unique($map)), 'each has a number of its own');
    foreach ($map as $original => $here) {
        assert_true($original === 49 || is_file(sprintf('%s/migrations/%06d.php', WALLOS_ROOT, $here)), "original $original is shipped as $here");
    }
});

wallos_test('databases of the original Wallos get every extension and keep their data', function () {
    $app = upstream_migrations_folder();
    $new = upstream_migrations_empty_database();
    upstream_migrations_run($new, $app);
    $expected = upstream_migrations_schema($new);
    $new->close();

    foreach ([68 => '5.11.1', 69 => '5.11.2', 78 => '6.2.1'] as $upTo => $version) {
        $original = upstream_migrations_folder($upTo);
        $db = upstream_migrations_empty_database();
        upstream_migrations_run($db, $original);
        upstream_migrations_remove($original);
        assert_true(!isset(upstream_migrations_schema($db)['table contracts']), "$version has no extension tables");
        $db->exec("INSERT INTO user (id, username, email, password, main_currency, avatar) VALUES (7, 'ann', 'a@example.test', 'x', 1, '0')");
        $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, user_id) VALUES (70, 'Video', 9.5, 1, '2027-01-31', 3, 1, 7)");

        assert_contains('remapped', upstream_migrations_run($db, $app), "$version is recognised");
        assert_same($expected, upstream_migrations_schema($db), "$version ends with the schema of a new installation");
        assert_same('ann', $db->querySingle('SELECT username FROM user WHERE id = 7'), "$version keeps its users");
        assert_same(9.5, $db->querySingle('SELECT price FROM subscriptions WHERE id = 70'), "$version keeps its subscriptions");
        assert_contains('No migrations to run', upstream_migrations_run($db, $app), "$version is done after one run");
        $db->close();
    }
    upstream_migrations_remove($app);
});

wallos_test('a database an earlier release took over without vehicles and children is repaired', function () {
    $app = upstream_migrations_folder();
    foreach ([69, 78] as $upTo) {
        $original = upstream_migrations_folder($upTo);
        $db = upstream_migrations_empty_database();
        upstream_migrations_run($db, $original);
        upstream_migrations_remove($original);
        // What v5.11.2-ext.4 did: every number plus 54, then its own migrations up to 000132.
        for ($n = $upTo; $n >= 47; $n--) {
            $db->exec(sprintf("UPDATE migrations SET migration = 'migrations/%06d.php' WHERE migration LIKE '%%%06d.php'", $n + 54, $n));
        }
        $old = upstream_migrations_folder();
        foreach (range(133, 141) as $n) {
            unlink(sprintf('%s/migrations/%06d.php', $old, $n));
        }
        // 000128 and 000129 only warned about the missing tables back then.
        foreach ([124, 128, 129] as $n) {
            file_put_contents(sprintf('%s/migrations/%06d.php', $old, $n), '<?php');
        }
        upstream_migrations_run($db, $old);
        upstream_migrations_remove($old);
        assert_true(!isset(upstream_migrations_schema($db)['table vehicles']), 'the tables are missing before');
        $db->exec("INSERT INTO contracts (id, user_id, name) VALUES (5, 1, 'Gym')");

        assert_contains('Skipped extension migrations', upstream_migrations_run($db, $app), 'the gap is recognised');
        $schema = upstream_migrations_schema($db);
        foreach (['table vehicles', 'table children', 'table login_attempts'] as $table) {
            assert_true(isset($schema[$table]), "$table exists afterwards");
        }
        assert_true(in_array('tax_due', $schema['table vehicles'], true), 'later vehicle columns exist, too');
        assert_same('Gym', $db->querySingle('SELECT name FROM contracts WHERE id = 5'), 'contracts stay');
        $db->close();
    }
    upstream_migrations_remove($app);
});

wallos_test('a database from a newer original version is refused before anything changes', function () {
    $db = upstream_migrations_file();
    $db->exec("CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT)");
    $db->exec("INSERT INTO migrations (migration) VALUES ('migrations/000047.php'), ('migrations/000999.php')");
    $app = upstream_migrations_folder();
    assert_contains('newer version', upstream_migrations_run($db, $app), 'refused, and says why');
    assert_same(2, $db->querySingle('SELECT COUNT(*) FROM migrations'), 'records untouched');
    upstream_migrations_remove($app);
    $db->close();
});

wallos_test('a first category with a name of its own is a real category', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'bob');
    $db->exec('DELETE FROM categories WHERE user_id = 2');
    $db->exec("INSERT INTO categories (id, name, user_id) VALUES (900, 'Familie', 2), (901, 'Video', 2)");
    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, user_id, category_id)
               VALUES (950, 'Both', 1, 1, '2026-12-01', 3, 1, 2, 900)");
    require_once WALLOS_ROOT . '/includes/subscription_categories.php';
    saveSubscriptionCategories($db, 950, [900, 901]);
    require WALLOS_ROOT . '/migrations/000140.php';
    assert_same([900, 901], getCategoriesBySubscription($db, [['id' => 950]])[950], 'the migration leaves it');
    assert_same([900, 901], withoutNoCategory($db, 2, [900, 901]), 'saving leaves it');

    $db->exec("UPDATE categories SET name = 'Keine Kategorie' WHERE id = 900");
    assert_same([901], withoutNoCategory($db, 2, [900, 901]), 'the German default counts as "No category"');
    $db->close();
});

wallos_test('the data import refuses accounts with extension data and changes nothing', function () {
    require_once WALLOS_ROOT . '/includes/user_data_transfer.php';
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'bob');
    $logos = WALLOS_TEST_TMP . '/';
    $export = json_encode(wallos_export_user_data($db, 2, $logos));
    $currencies = $db->querySingle('SELECT GROUP_CONCAT(id) FROM currencies WHERE user_id = 2');
    $db->exec("INSERT INTO contracts (user_id, name) VALUES (2, 'Gym')");
    try {
        wallos_import_user_data($db, 2, $export, $logos);
        assert_true(false, 'must be refused');
    } catch (WallosImportException $error) {
        assert_contains('contracts', $error->getMessage(), 'says why');
    }
    assert_same($currencies, $db->querySingle('SELECT GROUP_CONCAT(id) FROM currencies WHERE user_id = 2'), 'currencies untouched');
    $db->exec('DELETE FROM contracts WHERE user_id = 2');
    assert_true(is_array(wallos_import_user_data($db, 2, $export, $logos)), 'without them it runs');
    $db->close();
});

wallos_test('opening a page moves overdue payments like the daily job, back to the 31st', function () {
    $db = wallos_test_open_database();
    wallos_test_create_user($db, 2, 'bob');
    $today = new DateTime('today');
    $start = new DateTime($today->format('Y') - 1 . '-01-31');
    $next = new DateTime($today->format('Y') - 1 . '-02-28');
    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, start_date, anchor_date, cycle, frequency, user_id, auto_renew, inactive, archived)
               VALUES (950, 'Month end', 1, 1, '" . $next->format('Y-m-d') . "', '" . $start->format('Y-m-d') . "', '" . $start->format('Y-m-d') . "', 3, 1, 2, 1, 0, 0)");
    $userId = 2;
    include WALLOS_ROOT . '/includes/update_next_payment.php';
    $result = new DateTime($db->querySingle('SELECT next_payment FROM subscriptions WHERE id = 950'));
    assert_true($result >= $today, 'no longer overdue');
    assert_same($result->format('t'), $result->format('d'), 'on the last day of its month');
    $db->close();
});

wallos_test('a new subscription links its payers, categories and billing day to itself, not to the price history row', function () {
    $source = file_get_contents(WALLOS_ROOT . '/endpoints/subscription/add.php');
    assert_contains('$savedSubscriptionId = $isEdit ? intval($id) : $newId;', $source, 'uses the id taken right after the insert');
    assert_true(strpos($source, '$newId = $db->lastInsertRowID();') < strpos($source, 'INSERT INTO subscription_price_changes'), 'taken before the history insert');
});
