<?php
class AssertionFailure extends Exception {}

function assertEq($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new AssertionFailure(($msg !== '' ? "$msg: " : '') .
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $c, string $msg = ''): void {
    if (!$c) {
        throw new AssertionFailure($msg !== '' ? $msg : 'expected true');
    }
}

function assertThrows(string $class, callable $fn): void {
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new AssertionFailure("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new AssertionFailure("expected $class, nothing thrown");
}

function assertApiCode(string $code, callable $fn): void {
    try { $fn(); } catch (ApiError $e) { assertEq($code, $e->errorCode); return; }
    throw new AssertionFailure("expected ApiError $code, nothing thrown");
}
/** Drops/creates the test database, applies schema + seed, returns test PDO. */
function resetDb(): PDO {
    $cfg = require __DIR__ . '/../config/config.php';
    $db = $cfg['db'];
    $name = $db['test_name'];
    $admin = new PDO("mysql:host={$db['host']};charset=utf8mb4", $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = DB::connect(true);
    foreach (['schema.sql', 'seed.sql'] as $file) {
        runSql($pdo, (string)file_get_contents(__DIR__ . '/../sql/' . $file));
    }
    return $pdo;
}

function now(string $iso): DateTimeImmutable {
    return new DateTimeImmutable($iso, new DateTimeZone('Asia/Karachi'));
}

/** Runs a multi-statement SQL string one statement at a time so any failure throws. Strips comments first; string literals must not contain ';' or comment markers. */
function runSql(PDO $pdo, string $sql): void {
    $sql = preg_replace('~/\*.*?\*/~s', '', $sql);
    $sql = preg_replace('~(--|#)[^\r\n]*~', '', $sql);
    foreach (explode(';', $sql) as $stmt) {
        if (trim($stmt) !== '') {
            $pdo->query($stmt)->closeCursor(); // query+close handles SELECTs too
        }
    }
}
