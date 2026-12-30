<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\PaymentGatewayInterface;
use App\Http\HttpException;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use PDO;
use RuntimeException;
use Throwable;

class WalletService
{
    private const HANDLED_EVENTS = [
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.canceled',
        'payment_intent.processing',
    ];

    public function __construct(
        private PDO $pdo,
        private PaymentGatewayInterface $gateway,
        private TransactionRepository $transactions,
        private UserRepository $users
    ) {
    }

    public function createDeposit(float $amount, string $currency, int $userId): array
    {
        if ($amount <= 0) {
            throw new HttpException('Debes enviar un "amount" numérico mayor a 0.', 400);
        }

        if (!$this->users->exists($userId)) {
            throw new HttpException("El usuario #{$userId} no existe.", 404);
        }

        $cleanCurrency = strtolower(trim($currency)) ?: 'usd';
        $amountInCents = (int) round($amount * 100);

        $paymentIntent = $this->gateway->createPayment($amountInCents, $cleanCurrency, $userId);

        $this->transactions->create(
            $userId,
            (string) $paymentIntent['id'],
            number_format($amount, 2, '.', ''),
            $cleanCurrency,
            (string) $paymentIntent['status'],
            json_encode($paymentIntent) ?: '{}'
        );

        return [
            'message'        => 'Intento de depósito creado correctamente.',
            'transaction_id' => $paymentIntent['id'],
            'status'         => $paymentIntent['status'],
            'amount'         => $amount,
            'currency'       => $cleanCurrency,
            'user_id'        => $userId,
        ];
    }

    public function getTransactionStatus(string $transactionId): array
    {
        $stripeTx = $this->gateway->getPaymentStatus($transactionId);
        $localRecord = $this->transactions->findWithUserByGatewayId($transactionId);

        return [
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
        ];
    }

    public function handleStripeEvent(array $event): array
    {
        $eventType = (string) ($event['type'] ?? '');

        if (!in_array($eventType, self::HANDLED_EVENTS, true)) {
            return [
                'handled' => false,
                'message' => "Evento '{$eventType}' ignorado.",
            ];
        }

        $pi = $event['data']['object'] ?? null;
        if (!is_array($pi) || empty($pi['id'])) {
            throw new HttpException('Objeto PaymentIntent inválido en el evento.', 400);
        }

        $gatewayId = (string) $pi['id'];
        $newStatus = (string) ($pi['status'] ?? 'unknown');
        $amount    = round(((int) ($pi['amount'] ?? 0)) / 100, 2);
        $currency  = strtolower((string) ($pi['currency'] ?? 'usd'));
        $userId    = isset($pi['metadata']['user_id']) ? (int) $pi['metadata']['user_id'] : 1;
        $rawJson   = json_encode($pi) ?: '{}';

        $this->pdo->beginTransaction();

        try {
            $tx = $this->transactions->findByGatewayIdForUpdate($gatewayId);

            if (!$tx) {
                if (!$this->users->exists($userId)) {
                    $this->pdo->rollBack();
                    error_log("[WEBHOOK] Usuario #{$userId} no existe para la transacción {$gatewayId}.");

                    return [
                        'handled'        => false,
                        'event'          => $eventType,
                        'transaction_id' => $gatewayId,
                        'message'        => "Usuario #{$userId} no encontrado. Evento ignorado.",
                    ];
                }

                // INSERT IGNORE evita errores si dos webhooks para una transacción nueva llegan a la vez
                $this->transactions->insertIgnore(
                    $userId,
                    $gatewayId,
                    number_format($amount, 2, '.', ''),
                    $currency,
                    $newStatus,
                    $rawJson
                );

                // Volver a consultar con FOR UPDATE para bloquear la fila recién creada (o la que insertó otro proceso)
                $tx = $this->transactions->findByGatewayIdForUpdate($gatewayId);
                if (!$tx) {
                    throw new RuntimeException("No se pudo recuperar la transacción {$gatewayId}.");
                }
            }

            $alreadyCredited = (int) $tx['credited'] === 1;
            $creditedNow     = false;

            if ($eventType === 'payment_intent.succeeded' && !$alreadyCredited) {
                $this->users->incrementBalance(
                    (int) $tx['user_id'],
                    number_format((float) $tx['amount'], 2, '.', '')
                );
                $this->transactions->markAsCredited((int) $tx['id'], $newStatus, $rawJson);

                $creditedNow = true;
            } elseif ($alreadyCredited && $eventType !== 'payment_intent.succeeded') {
                // Evitar que un evento tardío (ej. "processing") sobrescriba una transacción ya acreditada
                $newStatus = (string) $tx['status'];
            } else {
                $this->transactions->updateStatus((int) $tx['id'], $newStatus, $rawJson);
            }

            $this->pdo->commit();

            return [
                'handled'          => true,
                'event'            => $eventType,
                'transaction_id'   => $gatewayId,
                'status'           => $newStatus,
                'credited_now'     => $creditedNow,
                'already_credited' => $alreadyCredited,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
