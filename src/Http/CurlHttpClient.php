<?php

declare(strict_types=1);

namespace App\Http;

use App\Contracts\HttpClientInterface;
use RuntimeException;

class CurlHttpClient implements HttpClientInterface
{
    public function __construct(private int $timeoutSeconds = 15)
    {
    }

    public function request(string $method, string $url, array $headers = [], array $data = []): array
    {
        $ch = curl_init($url);

        if ($ch === false) {
            throw new RuntimeException('No se pudo inicializar cURL.', 500);
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if (strtoupper($method) === 'POST') {
            $options[CURLOPT_POST]       = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($data);
        }

        curl_setopt_array($ch, $options);

        $rawResponse = curl_exec($ch);
        $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError   = curl_error($ch);
        curl_close($ch);

        if ($rawResponse === false) {
            error_log('[CURL ERROR] ' . $curlError);
            throw new HttpException('Error de red al conectar con el servicio externo.', 502);
        }

        return [
            'status' => $httpCode,
            'body'   => (string) $rawResponse,
        ];
    }
}
