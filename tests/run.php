<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/TestCase.php';

$only = $argv[1] ?? null;
$files = glob(__DIR__ . '/*Test.php');
sort($files);
$pass = 0;
$fail = 0;
foreach ($files as $file) {
    if ($only !== null && basename($file) !== basename($only)) {
        continue;
    }
    $before = get_defined_functions()['user'];
    require_once $file;
    $new = array_diff(get_defined_functions()['user'], $before);
    foreach ($new as $fn) {
        if (strpos($fn, 'test_') !== 0) {
            continue;
        }
        try {
            $fn();
            echo "PASS $fn\n";
            $pass++;
        } catch (Throwable $e) {
            echo "FAIL $fn: " . $e->getMessage() . "\n";
            $fail++;
        }
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
