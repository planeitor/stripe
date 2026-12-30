<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use AssertionError;
use Throwable;

class TestCase
{
    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $detail = sprintf(
                'Se esperaba %s, pero se obtuvo %s.',
                var_export($expected, true),
                var_export($actual, true)
            );
            throw new AssertionError($message !== '' ? "{$message} ({$detail})" : $detail);
        }
    }

    protected function assertTrue(bool $condition, string $message = 'Se esperaba true.'): void
    {
        if (!$condition) {
            throw new AssertionError($message);
        }
    }

    protected function assertFalse(bool $condition, string $message = 'Se esperaba false.'): void
    {
        if ($condition) {
            throw new AssertionError($message);
        }
    }

    protected function assertThrows(string $expectedClass, callable $fn, ?int $expectedStatusCode = null): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $expectedClass) {
                throw new AssertionError(sprintf(
                    'Se esperaba la excepción %s, pero se lanzó %s: %s',
                    $expectedClass,
                    get_class($e),
                    $e->getMessage()
                ));
            }

            if ($expectedStatusCode !== null && $e instanceof HttpException) {
                $this->assertSame(
                    $expectedStatusCode,
                    $e->getStatusCode(),
                    'Código HTTP inesperado en la excepción.'
                );
            }

            return;
        }

        throw new AssertionError("Se esperaba que se lanzara {$expectedClass}, pero no se lanzó ninguna excepción.");
    }
}
