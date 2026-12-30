<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

class TransactionRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function findWithUserByGatewayId(string $gatewayId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.user_id, t.status AS local_status, t.credited, t.updated_at,
                    u.name AS user_name, u.wallet_balance
             FROM transactions t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.gateway_transaction_id = :gateway_id
             LIMIT 1'
        );
        $stmt->execute([':gateway_id' => $gatewayId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    public function findByGatewayIdForUpdate(string $gatewayId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, amount, status, credited
             FROM transactions
             WHERE gateway_transaction_id = :gateway_id
             FOR UPDATE'
        );
        $stmt->execute([':gateway_id' => $gatewayId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    public function create(
        int $userId,
        string $gatewayId,
        string $amount,
        string $currency,
        string $status,
        string $rawPayload
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO transactions (user_id, gateway_transaction_id, amount, currency, status, credited, raw_payload)
             VALUES (:user_id, :gateway_id, :amount, :currency, :status, 0, :raw_payload)'
        );
        $stmt->execute([
            ':user_id'     => $userId,
            ':gateway_id'  => $gatewayId,
            ':amount'      => $amount,
            ':currency'    => $currency,
            ':status'      => $status,
            ':raw_payload' => $rawPayload,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function insertIgnore(
        int $userId,
        string $gatewayId,
        string $amount,
        string $currency,
        string $status,
        string $rawPayload
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO transactions (user_id, gateway_transaction_id, amount, currency, status, credited, raw_payload)
             VALUES (:user_id, :gateway_id, :amount, :currency, :status, 0, :raw_payload)'
        );
        $stmt->execute([
            ':user_id'     => $userId,
            ':gateway_id'  => $gatewayId,
            ':amount'      => $amount,
            ':currency'    => $currency,
            ':status'      => $status,
            ':raw_payload' => $rawPayload,
        ]);
    }

    public function markAsCredited(int $transactionId, string $status, string $rawPayload): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE transactions
             SET status = :status, credited = 1, raw_payload = :raw_payload
             WHERE id = :id'
        );
        $stmt->execute([
            ':status'      => $status,
            ':raw_payload' => $rawPayload,
            ':id'          => $transactionId,
        ]);
    }

    public function updateStatus(int $transactionId, string $status, string $rawPayload): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE transactions
             SET status = :status, raw_payload = :raw_payload
             WHERE id = :id'
        );
        $stmt->execute([
            ':status'      => $status,
            ':raw_payload' => $rawPayload,
            ':id'          => $transactionId,
        ]);
    }
}
