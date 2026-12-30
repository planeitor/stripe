<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\Database;
use App\Contracts\PaymentGatewayInterface;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use App\Services\WalletService;
use PDO;
use PDOException;
use Tests\TestCase;

class StubGateway implements PaymentGatewayInterface
{
    public function createPayment(int $amountInCents, string $currency, int $userId): array
    {
        return [
            'id'       => 'pi_stub_' . bin2hex(random_bytes(4)),
            'status'   => 'requires_payment_method',
            'amount'   => $amountInCents,
            'currency' => $currency,
        ];
    }

    public function getPaymentStatus(string $transactionId): array
    {
        return [
            'id'       => $transactionId,
            'status'   => 'succeeded',
            'amount'   => 1500,
            'currency' => 'usd',
            'created'  => time(),
        ];
    }

    public function verifyWebhook(string $payload, string $signatureHeader): array
    {
        return json_decode($payload, true) ?: [];
    }
}

class WalletIntegrationTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $users;
    private TransactionRepository $transactions;
    private WalletService $wallet;

    public function __construct()
    {
        $this->pdo          = Database::getConnection();
        $this->users        = new UserRepository($this->pdo);
        $this->transactions = new TransactionRepository($this->pdo);
        $this->wallet       = new WalletService($this->pdo, new StubGateway(), $this->transactions, $this->users);
    }

    public function testCreateAndFindTransactionWithUser(): void
    {
        $userId = $this->createTempUser(10.00);
        $gatewayId = 'pi_int_' . bin2hex(random_bytes(6));

        try {
            $this->assertTrue($this->users->exists($userId));

            $txId = $this->transactions->create($userId, $gatewayId, '25.50', 'usd', 'requires_payment_method', '{}');
            $this->assertTrue($txId > 0);

            $record = $this->transactions->findWithUserByGatewayId($gatewayId);
            $this->assertTrue(is_array($record));
            $this->assertSame($userId, (int) $record['user_id']);
            $this->assertSame('requires_payment_method', $record['local_status']);
            $this->assertSame(0, (int) $record['credited']);
            $this->assertSame('10.00', (string) $record['wallet_balance']);
        } finally {
            $this->cleanup($userId, [$gatewayId]);
        }
    }

    public function testInsertIgnoreHandlesDuplicateGatewayId(): void
    {
        $userId = $this->createTempUser();
        $gatewayId = 'pi_int_' . bin2hex(random_bytes(6));

        try {
            $this->transactions->insertIgnore($userId, $gatewayId, '15.00', 'usd', 'processing', '{}');
            $this->transactions->insertIgnore($userId, $gatewayId, '99.00', 'usd', 'succeeded', '{}');

            $record = $this->transactions->findWithUserByGatewayId($gatewayId);
            $this->assertTrue(is_array($record));
            $this->assertSame('processing', $record['local_status']);
        } finally {
            $this->cleanup($userId, [$gatewayId]);
        }
    }

    public function testForeignKeyPreventsTransactionForMissingUser(): void
    {
        $missingUserId = 999999999;
        $gatewayId = 'pi_int_' . bin2hex(random_bytes(6));

        $this->assertThrows(
            PDOException::class,
            fn () => $this->transactions->create($missingUserId, $gatewayId, '5.00', 'usd', 'pending', '{}')
        );
    }

    public function testHandleStripeEventCreditsRealBalanceOnce(): void
    {
        $userId = $this->createTempUser(0.00);
        $gatewayId = 'pi_int_' . bin2hex(random_bytes(6));

        try {
            $this->transactions->create($userId, $gatewayId, '12.50', 'usd', 'requires_payment_method', '{}');

            $event = [
                'type' => 'payment_intent.succeeded',
                'data' => [
                    'object' => [
                        'id'       => $gatewayId,
                        'status'   => 'succeeded',
                        'amount'   => 1250,
                        'currency' => 'usd',
                        'metadata' => ['user_id' => (string) $userId],
                    ],
                ],
            ];

            $first = $this->wallet->handleStripeEvent($event);
            $this->assertTrue($first['credited_now']);
            $this->assertFalse($first['already_credited']);

            $second = $this->wallet->handleStripeEvent($event);
            $this->assertFalse($second['credited_now']);
            $this->assertTrue($second['already_credited']);

            $user = $this->users->findById($userId);
            $this->assertSame('12.50', (string) $user['wallet_balance']);

            $record = $this->transactions->findWithUserByGatewayId($gatewayId);
            $this->assertSame(1, (int) $record['credited']);
            $this->assertSame('succeeded', $record['local_status']);
        } finally {
            $this->cleanup($userId, [$gatewayId]);
        }
    }

    public function testHandleStripeEventInsertsNewWebhookAndIgnoresLateEvent(): void
    {
        $userId = $this->createTempUser(5.00);
        $gatewayId = 'pi_int_' . bin2hex(random_bytes(6));

        try {
            $succeededEvent = [
                'type' => 'payment_intent.succeeded',
                'data' => [
                    'object' => [
                        'id'       => $gatewayId,
                        'status'   => 'succeeded',
                        'amount'   => 2000,
                        'currency' => 'usd',
                        'metadata' => ['user_id' => (string) $userId],
                    ],
                ],
            ];

            $first = $this->wallet->handleStripeEvent($succeededEvent);
            $this->assertTrue($first['handled']);
            $this->assertTrue($first['credited_now']);

            $lateEvent = [
                'type' => 'payment_intent.processing',
                'data' => [
                    'object' => [
                        'id'       => $gatewayId,
                        'status'   => 'processing',
                        'amount'   => 2000,
                        'currency' => 'usd',
                        'metadata' => ['user_id' => (string) $userId],
                    ],
                ],
            ];

            $late = $this->wallet->handleStripeEvent($lateEvent);
            $this->assertSame('succeeded', $late['status']);

            $record = $this->transactions->findWithUserByGatewayId($gatewayId);
            $this->assertSame('succeeded', $record['local_status']);
            $this->assertSame('25.00', (string) $record['wallet_balance']);
        } finally {
            $this->cleanup($userId, [$gatewayId]);
        }
    }

    private function createTempUser(float $initialBalance = 0.00): int
    {
        $email = 'int_' . bin2hex(random_bytes(6)) . '@test.local';
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (name, email, wallet_balance) VALUES (:name, :email, :balance)'
        );
        $stmt->execute([
            ':name'    => 'Usuario Integración',
            ':email'   => $email,
            ':balance' => number_format($initialBalance, 2, '.', ''),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function cleanup(int $userId, array $gatewayIds): void
    {
        foreach ($gatewayIds as $gatewayId) {
            $stmt = $this->pdo->prepare('DELETE FROM transactions WHERE gateway_transaction_id = :gid');
            $stmt->execute([':gid' => $gatewayId]);
        }

        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
    }
}
