<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

class UserRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function exists(int $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    public function findById(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, email, wallet_balance
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    public function incrementBalance(int $userId, string $amount): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET wallet_balance = wallet_balance + :amount
             WHERE id = :user_id'
        );
        $stmt->execute([
            ':amount'  => $amount,
            ':user_id' => $userId,
        ]);
    }
}
