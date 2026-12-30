<?php

declare(strict_types=1);

namespace App\Services;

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

    public function __construct(private PDO $pdo)
    {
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
            throw new RuntimeException('Objeto PaymentIntent inválido en el evento.', 400);
        }

        $gatewayId = (string) $pi['id'];
        $newStatus = (string) ($pi['status'] ?? 'unknown');
        $amount    = round(((int) ($pi['amount'] ?? 0)) / 100, 2);
        $currency  = strtolower((string) ($pi['currency'] ?? 'usd'));
        $userId    = isset($pi['metadata']['user_id']) ? (int) $pi['metadata']['user_id'] : 1;
        $rawJson   = json_encode($pi);

        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, user_id, amount, status, credited
                 FROM transactions
                 WHERE gateway_transaction_id = :gateway_id
                 FOR UPDATE'
            );
            $stmt->execute([':gateway_id' => $gatewayId]);
            $tx = $stmt->fetch();

            if (!$tx) {
                $insert = $this->pdo->prepare(
                    'INSERT INTO transactions (user_id, gateway_transaction_id, amount, currency, status, credited, raw_payload)
                     VALUES (:user_id, :gateway_id, :amount, :currency, :status, 0, :raw_payload)'
                );
                $insert->execute([
                    ':user_id'     => $userId,
                    ':gateway_id'  => $gatewayId,
                    ':amount'      => number_format($amount, 2, '.', ''),
                    ':currency'    => $currency,
                    ':status'      => $newStatus,
                    ':raw_payload' => $rawJson,
                ]);

                $tx = [
                    'id'       => (int) $this->pdo->lastInsertId(),
                    'user_id'  => $userId,
                    'amount'   => $amount,
                    'status'   => $newStatus,
                    'credited' => 0,
                ];
            }

            $alreadyCredited = (int) $tx['credited'] === 1;
            $creditedNow     = false;

            if ($eventType === 'payment_intent.succeeded' && !$alreadyCredited) {
                $updateUser = $this->pdo->prepare(
                    'UPDATE users SET wallet_balance = wallet_balance + :amount WHERE id = :user_id'
                );
                $updateUser->execute([
                    ':amount'  => number_format((float) $tx['amount'], 2, '.', ''),
                    ':user_id' => (int) $tx['user_id'],
                ]);

                $updateTx = $this->pdo->prepare(
                    'UPDATE transactions
                     SET status = :status, credited = 1, raw_payload = :raw_payload
                     WHERE id = :id'
                );
                $updateTx->execute([
                    ':status'      => $newStatus,
                    ':raw_payload' => $rawJson,
                    ':id'          => (int) $tx['id'],
                ]);

                $creditedNow = true;
            } else {
                $updateTx = $this->pdo->prepare(
                    'UPDATE transactions
                     SET status = :status, raw_payload = :raw_payload
                     WHERE id = :id'
                );
                $updateTx->execute([
                    ':status'      => $newStatus,
                    ':raw_payload' => $rawJson,
                    ':id'          => (int) $tx['id'],
                ]);
            }

            $this->pdo->commit();

            return [
                'handled'        => true,
                'event'          => $eventType,
                'transaction_id' => $gatewayId,
                'status'         => $newStatus,
                'credited_now'   => $creditedNow,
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
