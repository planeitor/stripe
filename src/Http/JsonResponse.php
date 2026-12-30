<?php

declare(strict_types=1);

namespace App\Http;

use Throwable;

class JsonResponse
{
    public static function send(array $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    public static function requireMethod(string $expectedMethod): void
    {
        $expected = strtoupper($expectedMethod);
        $current  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));

        if ($current !== $expected) {
            self::send(['error' => "Método no permitido. Usa {$expected}."], 405);
            exit;
        }
    }

    public static function fromException(Throwable $e): void
    {
        if ($e instanceof HttpException) {
            $status = $e->getStatusCode();

            if ($status >= 500) {
                error_log("[HTTP {$status}] " . $e->getMessage());
            }

            self::send(['error' => $e->getMessage()], $status);
            return;
        }

        error_log('[ERROR 500] ' . $e->getMessage());
        self::send(['error' => 'Error interno del servidor.'], 500);
    }
}
