<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class StripeService
{
    private const API_BASE_URL = 'https://api.stripe.com/v1';
    private string $secretKey;

    public function __construct(?string $secretKey = null)
    {
        $this->secretKey = $secretKey ?? (getenv('STRIPE_SECRET_KEY') ?: '');

        if ($this->secretKey === '') {
            throw new RuntimeException('STRIPE_SECRET_KEY no está configurada en el entorno.', 500);
        }
    }

    public function getPaymentIntent(string $paymentIntentId): array
    {
        $cleanId = trim($paymentIntentId);
        if ($cleanId === '') {
            throw new RuntimeException('El ID de la transacción es obligatorio.', 400);
        }

        return $this->request('GET', '/payment_intents/' . rawurlencode($cleanId));
    }

    public function createPaymentIntent(int $amountInCents, string $currency, int $userId): array
    {
        if ($amountInCents <= 0) {
            throw new RuntimeException('El monto debe ser mayor a cero.', 400);
        }

        $payload = [
            'amount'               => $amountInCents,
            'currency'             => strtolower($currency),
            'metadata'             => [
                'user_id' => (string) $userId,
            ],
        ];

        return $this->request('POST', '/payment_intents', $payload);
    }

    private function request(string $method, string $endpoint, array $data = []): array
    {
        $url = self::API_BASE_URL . $endpoint;
        $ch = curl_init($url);

        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar cURL.', 500);
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->secretKey,
            ],
        ];

        if (strtoupper($method) === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($data);
        }

        curl_setopt_array($ch, $options);

        $rawResponse = curl_exec($ch);
        $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError   = curl_error($ch);
        curl_close($ch);

        if ($rawResponse === false) {
            throw new RuntimeException('Error de red al conectar con Stripe: ' . $curlError, 502);
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Respuesta inválida recibida desde Stripe.', 502);
        }

        if ($httpCode >= 400) {
            $stripeMessage = $decoded['error']['message'] ?? 'Error desconocido en Stripe.';
            throw new RuntimeException($stripeMessage, $httpCode);
        }

        return $decoded;
    }

    public function verifyWebhookSignature(
        string $payload,
        string $sigHeader,
        ?string $webhookSecret = null,
        int $toleranceSeconds = 300
    ): array {
        $secret = $webhookSecret ?? (getenv('STRIPE_WEBHOOK_SECRET') ?: '');

        if ($secret === '') {
            throw new RuntimeException('STRIPE_WEBHOOK_SECRET no está configurado.', 500);
        }

        if ($sigHeader === '') {
            throw new RuntimeException('Falta el header Stripe-Signature.', 400);
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $sigHeader) as $part) {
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
            throw new RuntimeException('Formato de Stripe-Signature inválido.', 400);
        }

        if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
            throw new RuntimeException('La firma del webhook ha expirado.', 400);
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
            throw new RuntimeException('Firma de webhook inválida.', 400);
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new RuntimeException('Payload JSON inválido.', 400);
        }

        return $event;
    }
}
