<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\HttpClientInterface;
use App\Http\HttpException;
use App\Services\StripeService;
use Tests\TestCase;

class FakeHttpClient implements HttpClientInterface
{
    public array $lastRequest = [];

    public function __construct(
        private int $status = 200,
        private string $body = '{}'
    ) {
    }

    public function request(string $method, string $url, array $headers = [], array $data = []): array
    {
        $this->lastRequest = [
            'method'  => $method,
            'url'     => $url,
            'headers' => $headers,
            'data'    => $data,
        ];

        return [
            'status' => $this->status,
            'body'   => $this->body,
        ];
    }
}

class StripeServiceTest extends TestCase
{
    private const TEST_SECRET = 'sk_test_fake_key';
    private const TEST_WEBHOOK_SECRET = 'whsec_test_fake_secret';

    public function testCreatePaymentSendsExpectedRequest(): void
    {
        $responseBody = json_encode(['id' => 'pi_123', 'status' => 'requires_payment_method']) ?: '{}';
        $http = new FakeHttpClient(200, $responseBody);
        $stripe = new StripeService(self::TEST_SECRET, $http);

        $result = $stripe->createPayment(500, 'USD', 1);

        $this->assertSame('pi_123', $result['id']);
        $this->assertSame('POST', $http->lastRequest['method']);
        $this->assertSame('https://api.stripe.com/v1/payment_intents', $http->lastRequest['url']);
        $this->assertSame(['Authorization: Bearer ' . self::TEST_SECRET], $http->lastRequest['headers']);
        $this->assertSame(500, $http->lastRequest['data']['amount']);
        $this->assertSame('usd', $http->lastRequest['data']['currency']);
        $this->assertSame('1', $http->lastRequest['data']['metadata']['user_id']);
    }

    public function testCreatePaymentRejectsNonPositiveAmount(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->createPayment(0, 'usd', 1),
            400
        );
    }

    public function testGetPaymentStatusTrimsAndEncodesId(): void
    {
        $responseBody = json_encode(['id' => 'pi_abc', 'status' => 'succeeded']) ?: '{}';
        $http = new FakeHttpClient(200, $responseBody);
        $stripe = new StripeService(self::TEST_SECRET, $http);

        $result = $stripe->getPaymentStatus('  pi_abc/test  ');

        $this->assertSame('succeeded', $result['status']);
        $this->assertSame('GET', $http->lastRequest['method']);
        $this->assertSame('https://api.stripe.com/v1/payment_intents/pi_abc%2Ftest', $http->lastRequest['url']);
    }

    public function testGetPaymentStatusRejectsEmptyId(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->getPaymentStatus('   '),
            400
        );
    }

    public function testGetPaymentStatusMapsStripe404Error(): void
    {
        $errorBody = json_encode(['error' => ['message' => 'No such payment_intent']]) ?: '{}';
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient(404, $errorBody));

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->getPaymentStatus('pi_missing'),
            404
        );
    }

    public function testGetPaymentStatusRejectsInvalidJsonResponse(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient(200, 'not-json'));

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->getPaymentStatus('pi_123'),
            502
        );
    }

    public function testVerifyWebhookAcceptsValidSignature(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());
        $payload = json_encode(['id' => 'evt_1', 'type' => 'payment_intent.succeeded']) ?: '{}';
        $timestamp = time();
        $signature = $this->signPayload($payload, $timestamp);

        $event = $stripe->verifyWebhook($payload, "t={$timestamp},v1={$signature}", self::TEST_WEBHOOK_SECRET);

        $this->assertSame('evt_1', $event['id']);
        $this->assertSame('payment_intent.succeeded', $event['type']);
    }

    public function testVerifyWebhookAcceptsHeaderWithMultipleV1Signatures(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());
        $payload = json_encode(['id' => 'evt_2', 'type' => 'payment_intent.processing']) ?: '{}';
        $timestamp = time();
        $validSig = $this->signPayload($payload, $timestamp);

        $header = "t={$timestamp},v1=firma_antigua,v1={$validSig}";
        $event = $stripe->verifyWebhook($payload, $header, self::TEST_WEBHOOK_SECRET);

        $this->assertSame('evt_2', $event['id']);
    }

    public function testVerifyWebhookRejectsMissingSignatureHeader(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->verifyWebhook('{}', '', self::TEST_WEBHOOK_SECRET),
            400
        );
    }

    public function testVerifyWebhookRejectsInvalidSignature(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());
        $timestamp = time();

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->verifyWebhook('{}', "t={$timestamp},v1=invalida", self::TEST_WEBHOOK_SECRET),
            400
        );
    }

    public function testVerifyWebhookRejectsExpiredTimestamp(): void
    {
        $stripe = new StripeService(self::TEST_SECRET, new FakeHttpClient());
        $payload = '{}';
        $oldTimestamp = time() - 600;
        $signature = $this->signPayload($payload, $oldTimestamp);

        $this->assertThrows(
            HttpException::class,
            fn () => $stripe->verifyWebhook($payload, "t={$oldTimestamp},v1={$signature}", self::TEST_WEBHOOK_SECRET),
            400
        );
    }

    private function signPayload(string $payload, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $payload, self::TEST_WEBHOOK_SECRET);
    }
}
