<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Config/Database.php';
require_once __DIR__ . '/../../src/Services/StripeService.php';
require_once __DIR__ . '/../../src/Services/WalletService.php';

use App\Config\Database;
use App\Services\StripeService;
use App\Services\WalletService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido. Usa POST.']);
    exit;
}

try {
    $rawPayload = file_get_contents('php://input') ?: '';
    $sigHeader  = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

    $stripe = new StripeService();
    $event  = $stripe->verifyWebhookSignature($rawPayload, $sigHeader);

    $wallet = new WalletService(Database::getConnection());
    $result = $wallet->handleStripeEvent($event);

    http_response_code(200);
    echo json_encode($result);
} catch (Throwable $e) {
    $code = ($e->getCode() >= 400 && $e->getCode() < 600) ? $e->getCode() : 500;
    http_response_code($code);
    echo json_encode(['error' => $e->getMessage()]);
}
