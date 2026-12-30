<?php

declare(strict_types=1);

namespace App\Contracts;

interface PaymentGatewayInterface
{
    /**
     * @param int $amountInCents Monto en la unidad mínima (ej. 2550 = $25.50)
     */
    public function createPayment(int $amountInCents, string $currency, int $userId): array;

    public function getPaymentStatus(string $transactionId): array;

    public function verifyWebhook(string $payload, string $signatureHeader): array;
}
