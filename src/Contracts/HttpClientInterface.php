<?php

declare(strict_types=1);

namespace App\Contracts;

interface HttpClientInterface
{
    /**
     * @param string[] $headers
     * @return array{status: int, body: string}
     */
    public function request(string $method, string $url, array $headers = [], array $data = []): array;
}
