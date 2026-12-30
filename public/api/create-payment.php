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
    $input    = json_decode(file_get_contents('php://input') ?: '', true) ?? [];
    $amount   = isset($input['amount']) ? (float) $input['amount'] : 0.0;
    $currency = isset($input['currency']) ? (string) $input['currency'] : 'usd';
    $userId   = isset($input['user_id']) ? (int) $input['user_id'] : 1;

    $pdo    = Database::getConnection();
    $wallet = new WalletService(
        $pdo,
        new StripeService(),
        new TransactionRepository($pdo),
        new UserRepository($pdo)
    );

    $result = $wallet->createDeposit($amount, $currency, $userId);

    JsonResponse::send($result, 201);
} catch (Throwable $e) {
    JsonResponse::fromException($e);
}
