<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/bootstrap.php';

use App\Config\Database;
use App\Http\JsonResponse;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use App\Services\StripeService;
use App\Services\WalletService;

JsonResponse::requireMethod('GET');

$transactionId = trim((string) ($_GET['id'] ?? ''));

if ($transactionId === '') {
    JsonResponse::send(['error' => 'Parámetro "id" requerido (ej. ?id=pi_xxx).'], 400);
    exit;
}

try {
    $pdo    = Database::getConnection();
    $wallet = new WalletService(
        $pdo,
        new StripeService(),
        new TransactionRepository($pdo),
        new UserRepository($pdo)
    );

    $result = $wallet->getTransactionStatus($transactionId);

    JsonResponse::send($result);
} catch (Throwable $e) {
    JsonResponse::fromException($e);
}
