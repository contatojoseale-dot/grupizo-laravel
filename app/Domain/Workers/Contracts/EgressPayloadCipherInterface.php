<?php

declare(strict_types=1);

namespace App\Domain\Workers\Contracts;

interface EgressPayloadCipherInterface
{
    public function encrypt(string $plaintext): string;

    public function decrypt(string $payload): string;
}
