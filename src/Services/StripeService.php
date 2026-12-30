<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\HttpClientInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Http\CurlHttpClient;
use App\Http\HttpException;
use RuntimeException;

class StripeService implements PaymentGatewayInterface
{
    private const API_BASE_URL = 'https://api.stripe.com/v1';
    private string $secretKey;
    private HttpClientInterface $httpClient;

    public function __construct(?string $secretKey = null, ?HttpClientInterface $httpClient = null)
    {
        $this->secretKey = $secretKey ?? (getenv('STRIPE_SECRET_KEY') ?: '');

        if ($this->secretKey === '') {
            throw new RuntimeException('STRIPE_SECRET_KEY no está configurada en el entorno.', 500);
        }

        $this->httpClient = $httpClient ?? new CurlHttpClient();
    }

    public function getPaymentStatus(string $transactionId): array
    {
        $cleanId = trim($transactionId);
        if ($cleanId === '') {
            throw new HttpException('El ID de la transacción es obligatorio.', 400);
        }

        return $this->request('GET', '/payment_intents/' . rawurlencode($cleanId));
    }

    public function createPayment(int $amountInCents, string $currency, int $userId): array
    {
        if ($amountInCents <= 0) {
            throw new HttpException('El monto debe ser mayor a cero.', 400);
        }

        $payload = [
            'amount'   => $amountInCents,
            'currency' => strtolower($currency),
            'metadata' => [
                'user_id' => (string) $userId,
            ],
        ];

        return $this->request('POST', '/payment_intents', $payload);
    }

    public function verifyWebhook(
        string $payload,
        string $signatureHeader,
        ?string $webhookSecret = null,
        int $toleranceSeconds = 300
    ): array {
        $secret = $webhookSecret ?? (getenv('STRIPE_WEBHOOK_SECRET') ?: '');

        if ($secret === '') {
            throw new RuntimeException('STRIPE_WEBHOOK_SECRET no está configurado.', 500);
        }

        if ($signatureHeader === '') {
            throw new HttpException('Falta el header Stripe-Signature.', 400);
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't') {
                $timestamp = $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || empty($signatures)) {
            throw new HttpException('Formato de Stripe-Signature inválido.', 400);
        }

        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            throw new HttpException('La firma del webhook ha expirado.', 400);
        }

        $signedPayload = $timestamp . '.' . $payload;
        $expectedSig   = hash_hmac('sha256', $signedPayload, $secret);

        $isValid = false;
        foreach ($signatures as $sig) {
            if (hash_equals($expectedSig, $sig)) {
                $isValid = true;
                break;
            }
        }

        if (!$isValid) {
            throw new HttpException('Firma de webhook inválida.', 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new HttpException('Payload JSON inválido.', 400);
        }

        return $event;
    }

    private function request(string $method, string $endpoint, array $data = []): array
    {
        $url     = self::API_BASE_URL . $endpoint;
        $headers = ['Authorization: Bearer ' . $this->secretKey];

        $response = $this->httpClient->request($method, $url, $headers, $data);
        $decoded  = json_decode($response['body'], true);

        if (!is_array($decoded)) {
            throw new HttpException('Respuesta inválida recibida desde Stripe.', 502);
        }

        if ($response['status'] >= 400) {
            $stripeMessage = $decoded['error']['message'] ?? 'Error desconocido en Stripe.';
            throw new HttpException($stripeMessage, $response['status']);
        }

        return $decoded;
    }
}
