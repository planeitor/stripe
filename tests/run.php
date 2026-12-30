<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Unit/StripeServiceTest.php';
require_once __DIR__ . '/Unit/WalletServiceTest.php';
require_once __DIR__ . '/Integration/WalletIntegrationTest.php';

use Tests\Integration\WalletIntegrationTest;
use Tests\Unit\StripeServiceTest;
use Tests\Unit\WalletServiceTest;

$mode = $argv[1] ?? '--unit';

$testClasses = match ($mode) {
    '--integration' => [WalletIntegrationTest::class],
    '--all'         => [StripeServiceTest::class, WalletServiceTest::class, WalletIntegrationTest::class],
    default         => [StripeServiceTest::class, WalletServiceTest::class],
};

$passed = 0;
$failed = 0;

foreach ($testClasses as $class) {
    try {
        $instance = new $class();
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] {$class} (inicialización) -> {$e->getMessage()}\n";
        continue;
    }

    $methods = get_class_methods($instance);

    foreach ($methods as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }

        try {
            $instance->$method();
            $passed++;
            echo "[PASS] {$class}::{$method}\n";
        } catch (Throwable $e) {
            $failed++;
            echo "[FAIL] {$class}::{$method} -> {$e->getMessage()}\n";
        }
    }
}

echo "\nResumen: {$passed} aprobadas, {$failed} fallidas.\n";
exit($failed > 0 ? 1 : 0);
