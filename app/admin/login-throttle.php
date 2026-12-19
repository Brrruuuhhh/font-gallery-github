<?php
declare(strict_types=1);

const ADMIN_LOGIN_WINDOW = 60;
const ADMIN_LOGIN_PER_SOURCE = 5;
const ADMIN_LOGIN_GLOBAL = 30;
const ADMIN_LOGIN_SOURCE_SLOTS = 4096;

function adminLoginSourceSlot(mixed $remoteAddress): int
{
    $packed = is_string($remoteAddress) && filter_var($remoteAddress, FILTER_VALIDATE_IP)
        ? inet_pton($remoteAddress) : false;
    if ($packed !== false && strlen($packed) === 16) {
        // Treat IPv4-mapped addresses like IPv4; share a bucket among IPv6 privacy addresses.
        $packed = substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
            ? substr($packed, 12) : substr($packed, 0, 8);
    }
    return 1 + (unpack('n', hash('sha256', $packed === false ? '' : $packed, true))[1] % ADMIN_LOGIN_SOURCE_SLOTS);
}

/** Reserve before parsing the body and before password verification. Both limits are shared via PostgreSQL. */
function adminReserveLoginAttempt(?PDO $connection = null): void
{
    $connection ??= adminDatabase();
    // Never trust forwarded headers; the web server may normalize REMOTE_ADDR for a trusted proxy.
    $slot = adminLoginSourceSlot($_SERVER['REMOTE_ADDR'] ?? null);
    $connection->beginTransaction();
    try {
        $connection->exec("SET LOCAL lock_timeout = '1s'");
        $select = $connection->prepare('SELECT slot, attempts, expires_at FROM admin_login_buckets '
            . 'WHERE slot IN (0, ?) ORDER BY slot FOR UPDATE');
        $select->execute([$slot]);
        $rows = $select->fetchAll();
        if (count($rows) !== 2) {
            throw new RuntimeException('Login throttle is not initialized.');
        }
        // Read the database clock after taking both locks, not before waiting for a competing worker.
        $now = (int) $connection->query('SELECT floor(EXTRACT(EPOCH FROM clock_timestamp()))::bigint')->fetchColumn();
        $retryAfter = 0;
        foreach ($rows as $row) {
            $limit = ((int) $row['slot'] === 0) ? ADMIN_LOGIN_GLOBAL : ADMIN_LOGIN_PER_SOURCE;
            if ((int) $row['expires_at'] > $now && (int) $row['attempts'] >= $limit) {
                $retryAfter = max($retryAfter, (int) $row['expires_at'] - $now);
            }
        }
        if ($retryAfter > 0) {
            throw new ApiException(429, 'LOGIN_THROTTLED', 'Слишком много попыток входа. Повторите позже.', [], $retryAfter);
        }
        $update = $connection->prepare('UPDATE admin_login_buckets SET attempts = ?, expires_at = ? WHERE slot = ?');
        foreach ($rows as $row) {
            $active = (int) $row['expires_at'] > $now;
            $attempts = $active ? (int) $row['attempts'] + 1 : 1;
            $limit = ((int) $row['slot'] === 0) ? ADMIN_LOGIN_GLOBAL : ADMIN_LOGIN_PER_SOURCE;
            // После исчерпания бюджета даём полный cooldown. Отклонённые запросы его не продлевают.
            $expires = !$active || $attempts === $limit ? $now + ADMIN_LOGIN_WINDOW : (int) $row['expires_at'];
            $update->execute([$attempts, $expires, $row['slot']]);
        }
        $connection->commit();
    } catch (Throwable $error) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        // Fail closed on storage or locking problems. Never fall through to password verification.
        throw $error;
    }
}
