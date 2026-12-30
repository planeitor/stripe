<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/Config/Database.php';
require_once __DIR__ . '/../../src/Services/StripeService.php';

use App\Config\Database;
use App\Services\StripeService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido. Usa POST.']);
    exit;
}

try {
    $input    = json_decode(file_get_contents('php://input') ?: '', true) ?? [];
    $amount   = isset($input['amount']) ? (float) $input['amount'] : 0.0;
    $currency = isset($input['currency']) ? strtolower((string) $input['currency']) : 'usd';
    $userId   = isset($input['user_id']) ? (int) $input['user_id'] : 1;

    if ($amount <= 0) {
        throw new RuntimeException('Debes enviar un "amount" numérico mayor a 0.', 400);
    }

    $stripe = new StripeService();
    $amountInCents = (int) round($amount * 100);
    $paymentIntent = $stripe->createPaymentIntent($amountInCents, $currency, $userId);

    $pdo = Database::getConnection();
    $stmt = $pdo->prepare(
        'INSERT INTO transactions (user_id, gateway_transaction_id, amount, currency, status, raw_payload)
         VALUES (:user_id, :gateway_id, :amount, :currency, :status, :raw_payload)'
    );

    $stmt->execute([
        ':user_id'     => $userId,
        ':gateway_id'  => $paymentIntent['id'],
        ':amount'      => number_format($amount, 2, '.', ''),
        ':currency'    => $currency,
        ':status'      => $paymentIntent['status'],
        ':raw_payload' => json_encode($paymentIntent),
    ]);

    http_response_code(201);
    echo json_encode([
        'message'        => 'Intento de depósito creado correctamente.',
        'transaction_id' => $paymentIntent['id'],
        'status'         => $paymentIntent['status'],
        'amount'         => $amount,
        'currency'       => $currency,
        'user_id'        => $userId,
    ]);
} catch (Throwable $e) {
    $code = ($e->getCode() >= 400 && $e->getCode() < 600) ? $e->getCode() : 500;
    http_response_code($code);
    echo json_encode(['error' => $e->getMessage()]);
}
