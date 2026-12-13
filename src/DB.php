<?php
class DB {
    public static function connect(bool $test = false): PDO {
        $cfg = require __DIR__ . '/../config/config.php';
        $db = $cfg['db'];
        $name = $test ? $db['test_name'] : $db['name'];
        $pdo = new PDO(
            "mysql:host={$db['host']};dbname={$name};charset=utf8mb4",
            $db['user'],
            $db['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $pdo->exec("SET time_zone = '+05:00'");
        return $pdo;
    }
}
