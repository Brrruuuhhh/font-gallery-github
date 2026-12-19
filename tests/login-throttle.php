<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/admin/bootstrap.php';

function throttleCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function throttleTestConnection(string $schema): PDO
{
    throttleCheck((bool) preg_match('/^throttle_test_[a-f0-9]{16}$/D', $schema), 'Invalid test schema');
    $connection = connectDatabase([
        'dsn' => getenv('FONT_GALLERY_TEST_PG_DSN'),
        'user' => getenv('PGUSER') ?: getenv('USER'),
        'password' => getenv('PGPASSWORD') ?: '',
    ]);
    $connection->exec('SET search_path TO ' . $schema);
    return $connection;
}

function throttleTestAttempt(PDO $connection): int
{
    try {
        adminReserveLoginAttempt($connection);
        return 200;
    } catch (ApiException $error) {
        throttleCheck($error->status === 429 && $error->errorCode === 'LOGIN_THROTTLED', 'Wrong error for denied attempt');
        throttleCheck($error->retryAfter >= 1 && $error->retryAfter <= ADMIN_LOGIN_WINDOW, 'Invalid Retry-After');
        return 429;
    }
}

if (empty(getenv('FONT_GALLERY_TEST_PG_DSN'))) {
    fwrite(STDERR, "Set FONT_GALLERY_TEST_PG_DSN to an isolated test database.\n");
    exit(1);
}
$_SERVER['REMOTE_ADDR'] = '192.0.2.19';
if (($argv[1] ?? '') === '--worker') {
    echo throttleTestAttempt(throttleTestConnection($argv[2])) . "\n";
    exit;
}

throttleCheck(adminLoginSourceSlot('192.0.2.1') === adminLoginSourceSlot('::ffff:c000:201'), 'IPv4 alias');
throttleCheck(adminLoginSourceSlot('2001:db8:0:1::1') === adminLoginSourceSlot('2001:db8:0:1::2'), 'IPv6 prefix policy');

$schema = 'throttle_test_' . bin2hex(random_bytes(8));
$connection = throttleTestConnection($schema);
$connection->exec('CREATE SCHEMA ' . $schema);
try {
    // Use real migrations on an isolated schema and a fresh table for every test run.
    $connection->exec(file_get_contents(BASE_DIR . '/database/schema.sql'));
    $connection->exec(file_get_contents(BASE_DIR . '/database/admin.sql'));
    $workers = [];
    for ($i = 0; $i < ADMIN_LOGIN_PER_SOURCE + 1; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $schema], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        throttleCheck(is_resource($process), 'Worker could not start');
        $workers[] = [$process, $pipes[1]];
    }
    $status = [];
    foreach ($workers as [$process, $stdout]) {
        $status[] = trim(stream_get_contents($stdout));
        fclose($stdout);
        throttleCheck(proc_close($process) === 0, 'Worker did not finish normally');
    }
    throttleCheck(count(array_filter($status, static fn ($value) => $value === '200')) === ADMIN_LOGIN_PER_SOURCE
        && in_array('429', $status, true), 'Incorrect shared budget');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
    throttleCheck(throttleTestAttempt($connection) === 429, 'Forwarded header must not choose a different budget');
    $connection->exec('UPDATE admin_login_buckets SET expires_at = 0');
    throttleCheck(throttleTestAttempt($connection) === 200, 'Expired cooldown must reopen budget');
    $connection->exec('UPDATE admin_login_buckets SET attempts = 30 WHERE slot = 0');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
    throttleCheck(throttleTestAttempt($connection) === 429, 'Global budget must apply to other peers');
    echo "PASS: shared login budget, cooldown and peer identity\n";
} finally {
    $connection->exec('DROP SCHEMA ' . $schema . ' CASCADE');
}
