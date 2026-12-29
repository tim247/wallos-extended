<?php
/*
  End-to-end checks of the security fixes taken over from the original Wallos,
  through the real pages on PHP's own web server and a throwaway copy of the
  application, plus the parts that only exist in Wallos Extended.
*/

require_once WALLOS_ROOT . '/includes/http_client.php';
require_once WALLOS_ROOT . '/includes/ssrf_helper.php';
require_once WALLOS_ROOT . '/includes/login_throttle.php';

function security_backports_app()
{
    $root = WALLOS_TEST_TMP . '/security-' . uniqid('', true);
    mkdir($root, 0700, true);
    foreach (glob(WALLOS_ROOT . '/*.php') as $file) {
        copy($file, $root . '/' . basename($file));
    }
    foreach (['api', 'endpoints', 'images/avatars', 'images/siteicons', 'includes', 'libs'] as $directory) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(WALLOS_ROOT . '/' . $directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        @mkdir("$root/$directory", 0700, true);
        foreach ($items as $item) {
            $target = "$root/$directory/" . $items->getSubPathname();
            $item->isDir() ? @mkdir($target, 0700, true) : copy($item->getPathname(), $target);
        }
    }
    mkdir("$root/db", 0700);
    @mkdir("$root/images/uploads/logos", 0700, true);
    copy(wallos_test_database(), "$root/db/wallos.db");
    $db = new SQLite3("$root/db/wallos.db");
    $db->busyTimeout(5000);
    foreach ([1 => 'admin', 2 => 'alice', 3 => 'bob'] as $id => $name) {
        wallos_test_create_user($db, $id, $name);
        $db->exec("UPDATE user SET password = '" . password_hash("$name-pass", PASSWORD_BCRYPT, ['cost' => 4]) . "', language = 'en', api_key = 'key-$name' WHERE id = $id");
        $db->exec("INSERT OR IGNORE INTO settings (user_id) VALUES ($id)");
        $db->exec("INSERT INTO household (id, name, user_id) VALUES (" . ($id * 100) . ", '$name', $id)");
        $db->exec("INSERT INTO categories (id, name, user_id) VALUES (" . ($id * 100) . ", 'cat', $id)");
        $db->exec("INSERT INTO payment_methods (id, name, icon, user_id) VALUES (" . ($id * 100) . ", 'pay', '', $id)");
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', $root],
        [1 => ['file', "$root/server.log", 'a'], 2 => ['file', "$root/server.log", 'a']], $pipes);
    register_shutdown_function(function () use ($process) {
        if (is_resource($process)) {
            proc_terminate($process);
        }
    });
    for ($i = 0; $i < 100 && !@fsockopen(...explode(':', $address)); $i++) {
        usleep(50000);
    }

    return [$db, "http://$address", $root, $process];
}

function security_backports_request($url, $jar, $post = null, $headers = [])
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    }
    $body = (string) curl_exec($ch);
    $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    return [$body, $location];
}

function security_backports_login($base, $jar, $name, $password)
{
    security_backports_request("$base/login.php", $jar);
    [, $location] = security_backports_request("$base/login.php", $jar, ['username' => $name, 'password' => $password]);

    return $location !== '' && !str_contains($location, 'login.php');
}

function security_backports_csrf($base, $jar)
{
    [$page] = security_backports_request("$base/profile.php", $jar);

    return preg_match('/csrfToken\s*=\s*["\']([0-9a-f]+)/', $page, $m) ? $m[1] : '';
}

wallos_test('the web pages enforce the sign-in, password, ownership and calendar token rules', function () {
    [$db, $base, $root, $process] = security_backports_app();
    $jar = "$root/a.cookies";
    $other = "$root/b.cookies";
    assert_true(security_backports_login($base, $jar, 'alice', 'alice-pass'), 'the right password signs in');
    assert_true(security_backports_login($base, $other, 'alice', 'alice-pass'), 'a second browser signs in');
    $csrf = security_backports_csrf($base, $jar);
    assert_true($csrf !== '', 'the page carries a CSRF token');

    // Subscriptions of others.
    $bobCurrency = wallos_test_currency_id(3, 0);
    $db->exec("INSERT INTO subscriptions (id, name, price, currency_id, next_payment, cycle, frequency, user_id, payer_user_id, payment_method_id, category_id)
        VALUES (77, 'bobs', 5, $bobCurrency, '2030-01-01', 3, 1, 3, 300, 300, 300)");
    $db->exec('INSERT OR IGNORE INTO subscription_payers (subscription_id, payer_id) VALUES (77, 300)');
    $db->exec('INSERT OR IGNORE INTO subscription_categories (subscription_id, category_id) VALUES (77, 300)');
    $form = ['name' => 'mine', 'price' => '9', 'currency_id' => wallos_test_currency_id(2, 0), 'frequency' => 1, 'cycle' => 3,
        'next_payment' => '2030-01-01', 'start_date' => '', 'payment_method_id' => 200, 'payer_user_id' => 200, 'category_id' => 200,
        'notes' => '', 'url' => '', 'logo-url' => '', 'notify_days_before' => 0, 'replacement_subscription_id' => 0, 'csrf_token' => $csrf];
    [$body] = security_backports_request("$base/endpoints/subscription/add.php", $jar, $form + ['id' => 77]);
    assert_contains('does not belong to you', $body, 'editing a foreign subscription is refused');
    assert_same(300, $db->querySingle('SELECT payer_id FROM subscription_payers WHERE subscription_id = 77'), 'its payers are unchanged');
    assert_same(300, $db->querySingle('SELECT category_id FROM subscription_categories WHERE subscription_id = 77'), 'its categories are unchanged');
    security_backports_request("$base/endpoints/subscription/add.php", $jar, $form);
    $own = $db->querySingle("SELECT id FROM subscriptions WHERE user_id = 2 AND name = 'mine'");
    assert_true($own > 0, 'an own subscription can be added');
    security_backports_request("$base/endpoints/subscription/add.php", $jar, ['name' => 'renamed'] + $form + ['id' => $own]);
    assert_same('renamed', $db->querySingle("SELECT name FROM subscriptions WHERE id = $own"), 'and edited');

    // Calendar token.
    [$page] = security_backports_request("$base/calendar.php", $jar);
    $token = (string) $db->querySingle('SELECT ical_token FROM user WHERE id = 2');
    assert_true($token !== '' && str_contains($page, $token), 'the calendar page shows its own token');
    assert_not_contains('key-alice', $page, 'and not the API key');
    [$feed] = security_backports_request("$base/api/subscriptions/get_ical_feed.php?token=$token", "$root/none");
    assert_contains('BEGIN:VCALENDAR', $feed, 'the token opens the calendar');
    [$feed] = security_backports_request("$base/api/subscriptions/get_ical_feed.php?api_key=key-alice", "$root/none");
    assert_contains('BEGIN:VCALENDAR', $feed, 'calendar links from before the update keep working');
    [$api] = security_backports_request("$base/api/subscriptions/get_subscriptions.php?api_key=$token", "$root/none");
    assert_not_contains('renamed', $api, 'the calendar token does not open the API');

    // Password change.
    $db->exec("INSERT INTO login_tokens (user_id, token) VALUES (2, 'elsewhere')");
    $profile = ['firstname' => '', 'lastname' => '', 'email' => 'alice@example.com', 'avatar' => '0', 'main_currency' => wallos_test_currency_id(2, 0),
        'language' => 'en', 'password' => 'new-secret', 'confirm_password' => 'new-secret', 'csrf_token' => $csrf];
    security_backports_request("$base/endpoints/user/save_user.php", $jar, $profile);
    assert_true(password_verify('alice-pass', $db->querySingle('SELECT password FROM user WHERE id = 2')), 'no change without the current password');
    security_backports_request("$base/endpoints/user/save_user.php", $jar, $profile + ['current_password' => 'alice-pass']);
    assert_true(password_verify('new-secret', $db->querySingle('SELECT password FROM user WHERE id = 2')), 'change with the current password');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM login_tokens WHERE token = 'elsewhere'"), 'remember-me logins elsewhere end');
    [, $location] = security_backports_request("$base/profile.php", $jar);
    assert_same('', $location, 'this browser stays signed in');
    [, $location] = security_backports_request("$base/profile.php", $other);
    assert_contains('logout.php', $location, 'the other browser is signed out');

    // Throttle.
    for ($i = 0; $i < WALLOS_LOGIN_MAX_PER_USERNAME; $i++) {
        assert_same(false, security_backports_login($base, "$root/c.cookies", 'bob', "wrong$i"), 'a wrong password is refused');
    }
    assert_same(false, security_backports_login($base, "$root/c.cookies", 'bob', 'bob-pass'), 'further attempts have to wait');
    assert_true(security_backports_login($base, "$root/d.cookies", 'admin', 'admin-pass'), 'other accounts are not affected');
    $db->exec('UPDATE login_attempts SET attempted_at = attempted_at - ' . (WALLOS_LOGIN_WINDOW_SECONDS + 1));
    assert_true(security_backports_login($base, "$root/c.cookies", 'bob', 'bob-pass'), 'the wait ends');
    assert_same(0, $db->querySingle("SELECT COUNT(*) FROM login_attempts WHERE username = 'bob'"), 'a login clears the failures');

    foreach (explode("\n", file_get_contents("$root/server.log")) as $line) {
        assert_true(preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $line) !== 1, 'no PHP error: ' . $line);
    }
    proc_terminate($process);
    proc_close($process);
    $db->close();
});

wallos_test('the proxy decision follows no_proxy and refuses names only the proxy would resolve', function () {
    $names = ['http_proxy', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
    $before = array_map('getenv', array_combine($names, $names));
    try {
        array_map('putenv', $names);
        assert_same('', wallos_proxy_for_url('https://example.com/'), 'no proxy without the environment');
        assert_same(false, wallos_proxy_uses_remote_dns('https://example.com/'), 'and then local name resolution');

        putenv('https_proxy=http://proxy:3128');
        putenv('no_proxy=internal.example, .corp.example');
        assert_same(true, wallos_proxy_uses_remote_dns('https://example.com/'), 'an HTTP proxy resolves names itself');
        assert_same(false, wallos_proxy_uses_remote_dns('https://internal.example/'), 'an excluded host is reached directly');
        assert_same(false, wallos_proxy_uses_remote_dns('https://a.corp.example/'), 'so is an excluded domain');
        assert_same(true, wallos_proxy_uses_remote_dns('https://notinternal.example/'), 'a similar name is not excluded');

        putenv('https_proxy=socks5://proxy:1080');
        assert_same(false, wallos_proxy_uses_remote_dns('https://example.com/'), 'SOCKS5 honours the checked address');
    } finally {
        foreach ($before as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }
});

wallos_test('mail servers are checked as their owner: the instance server as the administrator', function () {
    require_once WALLOS_ROOT . '/includes/instance_config.php';
    foreach (['sendnotifications.php', 'sendcancellationnotifications.php'] as $file) {
        $source = file_get_contents(WALLOS_ROOT . '/endpoints/cronjobs/' . $file);
        assert_contains("\$email['smtpOwner'] = empty(\$row['instance_server']) ? \$userId : 1;", $source, $file . ' tells them apart');
    }
    assert_contains('validate_smtp_host(', file_get_contents(WALLOS_ROOT . '/endpoints/cronjobs/deadmanswitch.php'), 'the deadman switch checks too');
});

wallos_test('test files and temporary files are not served', function () {
    $ignored = array_map('trim', file(WALLOS_ROOT . '/.dockerignore'));
    foreach (['tests/', 'dev/', 'lxc/', '.tmp/'] as $directory) {
        assert_true(in_array($directory, $ignored, true), $directory . ' stays out of the image');
    }
    foreach (['nginx.default.conf', 'lxc/install.sh'] as $file) {
        $config = file_get_contents(WALLOS_ROOT . '/' . $file);
        assert_contains('^/(tests|dev|lxc)/', $config, $file . ' blocks the test files');
        assert_contains('/.tmp/', $config, $file . ' blocks the temp folder');
    }
});
