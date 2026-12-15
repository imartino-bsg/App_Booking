<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\HttpClient;
use RuntimeException;

final class FakeHttpClient implements HttpClient
{
    /** @var list<array{method:string,url:string,fields:array<string,string>,headers:array<string,string>}> */
    public array $requests = [];
    /** @var list<array<string,mixed>> */
    private array $responses = [];

    /** @param array<string,mixed> ...$responses */
    public function queue(array ...$responses): void
    {
        foreach ($responses as $r) {
            $this->responses[] = $r;
        }
    }

    public function postForm(string $url, array $fields): array
    {
        $this->requests[] = ['method' => 'POST', 'url' => $url, 'fields' => $fields, 'headers' => []];

        return $this->next();
    }

    public function getJson(string $url, array $headers = []): array
    {
        $this->requests[] = ['method' => 'GET', 'url' => $url, 'fields' => [], 'headers' => $headers];

        return $this->next();
    }

    /** @return array<string,mixed> */
    private function next(): array
    {
        if ($this->responses === []) {
            throw new RuntimeException('FakeHttpClient: nessuna risposta in coda');
        }

        return array_shift($this->responses);
    }
}
