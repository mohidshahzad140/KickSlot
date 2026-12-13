<?php
date_default_timezone_set('Asia/Karachi');

// Maps Payments\X -> src/Payments/X.php, and plain X -> src/X.php
spl_autoload_register(function (string $class): void {
    $path = __DIR__ . '/' . str_replace('\\', '/', $class) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
