<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Config/Database.php';
require_once __DIR__ . '/../../src/Services/StripeService.php';

use App\Config\Database;
use App\Services\StripeService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido. Usa GET.']);
    exit;
}

$transactionId = trim((string) ($_GET['id'] ?? ''));

if ($transactionId === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Parámetro "id" requerido (ej. ?id=pi_xxx).']);
    exit;
}

try {
    $stripe = new StripeService();
    $stripeTx = $stripe->getPaymentIntent($transactionId);

    $pdo = Database::getConnection();
    $stmt = $pdo->prepare(
        'SELECT t.id, t.user_id, t.status AS local_status, t.credited, t.updated_at,
                u.name AS user_name, u.wallet_balance
         FROM transactions t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.gateway_transaction_id = :gateway_id
         LIMIT 1'
    );
    $stmt->execute([':gateway_id' => $transactionId]);
    $localRecord = $stmt->fetch() ?: null;

    echo json_encode([
        'transaction_id' => $stripeTx['id'],
        'stripe' => [
            'status'   => $stripeTx['status'],
            'amount'   => $stripeTx['amount'] / 100,
            'currency' => strtoupper($stripeTx['currency']),
            'created'  => date('Y-m-d H:i:s', (int) $stripeTx['created']),
        ],
        'local' => $localRecord ? [
            'status'         => $localRecord['local_status'],
            'credited'       => (bool) $localRecord['credited'],
            'user_id'        => (int) $localRecord['user_id'],
            'user_name'      => $localRecord['user_name'],
            'wallet_balance' => (float) $localRecord['wallet_balance'],
            'updated_at'     => $localRecord['updated_at'],
        ] : null,
    ]);
} catch (Throwable $e) {
    $code = ($e->getCode() >= 400 && $e->getCode() < 600) ? $e->getCode() : 500;
    http_response_code($code);
    echo json_encode(['error' => $e->getMessage()]);
}
