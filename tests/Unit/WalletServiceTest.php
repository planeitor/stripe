<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\PaymentGatewayInterface;
use App\Http\HttpException;
use App\Repositories\TransactionRepository;
use App\Repositories\UserRepository;
use App\Services\WalletService;
use PDO;
use Tests\TestCase;

class FakePdo extends PDO
{
    public bool $active = false;
    public bool $committed = false;
    public bool $rolledBack = false;

    public function __construct()
    {
        // No se llama a parent::__construct() para evitar conexión real a MySQL
    }

    public function beginTransaction(): bool
    {
        $this->active = true;
        return true;
    }

    public function commit(): bool
    {
        $this->active = false;
        $this->committed = true;
        return true;
    }

    public function rollBack(): bool
    {
        $this->active = false;
        $this->rolledBack = true;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }
}

class FakeGateway implements PaymentGatewayInterface
{
    public int $createCalls = 0;

    public function createPayment(int $amountInCents, string $currency, int $userId): array
    {
        $this->createCalls++;

        return [
            'id'       => 'pi_fake_123',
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
            'amount'   => 500,
            'currency' => 'usd',
            'created'  => 1700000000,
        ];
    }

    public function verifyWebhook(string $payload, string $signatureHeader): array
    {
        return json_decode($payload, true) ?: [];
    }
}

class FakeUserRepository extends UserRepository
{
    /** @var array<int, array{name: string, wallet_balance: float}> */
    public array $users = [];

    public function __construct()
    {
    }

    public function exists(int $userId): bool
    {
        return isset($this->users[$userId]);
    }

    public function incrementBalance(int $userId, string $amount): void
    {
        $this->users[$userId]['wallet_balance'] += (float) $amount;
    }
}

class FakeTransactionRepository extends TransactionRepository
{
    /** @var array<string, array> */
    public array $byGatewayId = [];
    private int $nextId = 1;

    public function __construct()
    {
    }

    public function findWithUserByGatewayId(string $gatewayId): ?array
    {
        return $this->byGatewayId[$gatewayId] ?? null;
    }

    public function findByGatewayIdForUpdate(string $gatewayId): ?array
    {
        return $this->byGatewayId[$gatewayId] ?? null;
    }

    public function create(
        int $userId,
        string $gatewayId,
        string $amount,
        string $currency,
        string $status,
        string $rawPayload
    ): int {
        $id = $this->nextId++;
        $this->byGatewayId[$gatewayId] = [
            'id'       => $id,
            'user_id'  => $userId,
            'amount'   => (float) $amount,
            'currency' => $currency,
            'status'   => $status,
            'credited' => 0,
        ];

        return $id;
    }

    public function insertIgnore(
        int $userId,
        string $gatewayId,
        string $amount,
        string $currency,
        string $status,
        string $rawPayload
    ): void {
        if (!isset($this->byGatewayId[$gatewayId])) {
            $this->create($userId, $gatewayId, $amount, $currency, $status, $rawPayload);
        }
    }

    public function markAsCredited(int $transactionId, string $status, string $rawPayload): void
    {
        foreach ($this->byGatewayId as $key => $tx) {
            if ($tx['id'] === $transactionId) {
                $this->byGatewayId[$key]['status'] = $status;
                $this->byGatewayId[$key]['credited'] = 1;
            }
        }
    }

    public function updateStatus(int $transactionId, string $status, string $rawPayload): void
    {
        foreach ($this->byGatewayId as $key => $tx) {
            if ($tx['id'] === $transactionId) {
                $this->byGatewayId[$key]['status'] = $status;
            }
        }
    }
}

class WalletServiceTest extends TestCase
{
    private function makeService(): array
    {
        $pdo = new FakePdo();
        $gateway = new FakeGateway();
        $txRepo = new FakeTransactionRepository();
        $userRepo = new FakeUserRepository();
        $userRepo->users[1] = ['name' => 'Usuario Demo', 'wallet_balance' => 0.0];

        $service = new WalletService($pdo, $gateway, $txRepo, $userRepo);

        return [$service, $pdo, $gateway, $txRepo, $userRepo];
    }

    public function testCreateDepositRejectsNonPositiveAmountWithoutCallingGateway(): void
    {
        [$service, , $gateway] = $this->makeService();

        $this->assertThrows(HttpException::class, fn () => $service->createDeposit(0, 'usd', 1), 400);
        $this->assertSame(0, $gateway->createCalls);
    }

    public function testCreateDepositRejectsUnknownUserWithoutCallingGateway(): void
    {
        [$service, , $gateway] = $this->makeService();

        $this->assertThrows(HttpException::class, fn () => $service->createDeposit(10.0, 'usd', 99), 404);
        $this->assertSame(0, $gateway->createCalls);
    }

    public function testCreateDepositStoresTransactionLocally(): void
    {
        [$service, , $gateway, $txRepo] = $this->makeService();

        $result = $service->createDeposit(5.0, 'USD', 1);

        $this->assertSame(1, $gateway->createCalls);
        $this->assertSame('pi_fake_123', $result['transaction_id']);
        $this->assertSame('usd', $result['currency']);
        $this->assertTrue(isset($txRepo->byGatewayId['pi_fake_123']));
    }

    public function testHandleStripeEventIgnoresUnhandledEvent(): void
    {
        [$service] = $this->makeService();

        $result = $service->handleStripeEvent(['type' => 'charge.updated']);

        $this->assertFalse($result['handled']);
    }

    public function testHandleStripeEventCreditsBalanceOnceAndIsIdempotent(): void
    {
        [$service, $pdo, , $txRepo, $userRepo] = $this->makeService();
        $txRepo->create(1, 'pi_pay_1', '5.00', 'usd', 'requires_payment_method', '{}');

        $event = [
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id'       => 'pi_pay_1',
                    'status'   => 'succeeded',
                    'amount'   => 500,
                    'currency' => 'usd',
                    'metadata' => ['user_id' => '1'],
                ],
            ],
        ];

        $first = $service->handleStripeEvent($event);
        $this->assertTrue($first['credited_now']);
        $this->assertFalse($first['already_credited']);
        $this->assertTrue($pdo->committed);
        $this->assertSame(5.0, $userRepo->users[1]['wallet_balance']);

        $second = $service->handleStripeEvent($event);
        $this->assertFalse($second['credited_now']);
        $this->assertTrue($second['already_credited']);
        $this->assertSame(5.0, $userRepo->users[1]['wallet_balance']);
    }

    public function testHandleStripeEventDoesNotRevertStatusWhenLateEventArrives(): void
    {
        [$service, , , $txRepo] = $this->makeService();
        $txRepo->create(1, 'pi_pay_2', '10.00', 'usd', 'succeeded', '{}');
        $txRepo->markAsCredited(1, 'succeeded', '{}');

        $lateEvent = [
            'type' => 'payment_intent.processing',
            'data' => [
                'object' => [
                    'id'       => 'pi_pay_2',
                    'status'   => 'processing',
                    'amount'   => 1000,
                    'currency' => 'usd',
                    'metadata' => ['user_id' => '1'],
                ],
            ],
        ];

        $result = $service->handleStripeEvent($lateEvent);

        $this->assertSame('succeeded', $result['status']);
        $this->assertSame('succeeded', $txRepo->byGatewayId['pi_pay_2']['status']);
    }

    public function testHandleStripeEventIgnoresUnknownUserAndRollsBack(): void
    {
        [$service, $pdo, , $txRepo] = $this->makeService();

        $event = [
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id'       => 'pi_unknown_user',
                    'status'   => 'succeeded',
                    'amount'   => 500,
                    'currency' => 'usd',
                    'metadata' => ['user_id' => '999'],
                ],
            ],
        ];

        $result = $service->handleStripeEvent($event);

        $this->assertFalse($result['handled']);
        $this->assertTrue($pdo->rolledBack);
        $this->assertFalse(isset($txRepo->byGatewayId['pi_unknown_user']));
    }

    public function testHandleStripeEventInsertsNewTransactionFromWebhook(): void
    {
        [$service, , , $txRepo, $userRepo] = $this->makeService();

        $event = [
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id'       => 'pi_from_cli',
                    'status'   => 'succeeded',
                    'amount'   => 2000,
                    'currency' => 'usd',
                    'metadata' => ['user_id' => '1'],
                ],
            ],
        ];

        $result = $service->handleStripeEvent($event);

        $this->assertTrue($result['handled']);
        $this->assertTrue($result['credited_now']);
        $this->assertSame(1, $txRepo->byGatewayId['pi_from_cli']['credited']);
        $this->assertSame(20.0, $userRepo->users[1]['wallet_balance']);
    }
}
