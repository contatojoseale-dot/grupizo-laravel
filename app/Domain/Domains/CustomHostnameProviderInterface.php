<?php

declare(strict_types=1);

namespace App\Domain\Domains;

interface CustomHostnameProviderInterface
{
    /**
     * @return array<string, mixed>
     */
    public function create(string $hostname): array;

    /**
     * @return array<string, mixed>
     */
    public function details(string $providerHostnameId): array;

    public function remove(string $providerHostnameId): void;
}
