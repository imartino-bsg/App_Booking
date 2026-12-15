<?php

declare(strict_types=1);

namespace App\Auth;

interface HttpClient
{
    /**
     * @param array<string,string> $fields
     * @return array<string,mixed> risposta JSON decodificata; status >= 400 → RuntimeException
     */
    public function postForm(string $url, array $fields): array;

    /**
     * @param array<string,string> $headers nome => valore
     * @return array<string,mixed> risposta JSON decodificata; status >= 400 → RuntimeException
     */
    public function getJson(string $url, array $headers = []): array;
}
