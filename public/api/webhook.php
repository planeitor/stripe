<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';

use App\Config\Database;
use App\Http\JsonResponse;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use App\Services\StripeService;
use App\Services\WalletService;

JsonResponse::requireMethod('POST');

try {
    $rawPayload = file_get_contents('php://input') ?: '';
    $sigHeader  = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

    $pdo     = Database::getConnection();
    $gateway = new StripeService();
    $event   = $gateway->verifyWebhook($rawPayload, $sigHeader);

    $wallet = new WalletService(
        $pdo,
        $gateway,
        new TransactionRepository($pdo),
        new UserRepository($pdo)
    );
    $result = $wallet->handleStripeEvent($event);

    JsonResponse::send($result, 200);
} catch (Throwable $e) {
    JsonResponse::fromException($e);
}
