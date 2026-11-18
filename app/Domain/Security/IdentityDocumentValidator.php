<?php

declare(strict_types=1);

namespace App\Domain\Security;

final class IdentityDocumentValidator
{
    public function normalizeDocument(mixed $document): string
    {
        $raw = is_scalar($document) ? (string) $document : '';

        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    public function normalizePhone(mixed $phone): string
    {
        $raw = is_scalar($phone) ? (string) $phone : '';

        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    public function isValidPhone(string $phone): bool
    {
        return preg_match('/^[1-9]\d{9,14}$/', $phone) === 1;
    }

    public function isValidCpf(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf) === 1) {
            return false;
        }

        for ($position = 9; $position < 11; $position++) {
            $sum = 0;
            for ($index = 0; $index < $position; $index++) {
                $sum += (int) $cpf[$index] * (($position + 1) - $index);
            }
            $remainder = $sum % 11;
            $digit = $remainder < 2 ? 0 : 11 - $remainder;
            if ((int) $cpf[$position] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public function isValidCnpj(string $cnpj): bool
    {
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj) === 1) {
            return false;
        }

        $firstWeights = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $secondWeights = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        foreach ([[$firstWeights, 12], [$secondWeights, 13]] as [$weights, $position]) {
            $sum = 0;
            foreach ($weights as $index => $weight) {
                $sum += (int) $cnpj[$index] * $weight;
            }
            $remainder = $sum % 11;
            $digit = $remainder < 2 ? 0 : 11 - $remainder;
            if ((int) $cnpj[$position] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public function isValidCpfOrCnpj(string $digits): bool
    {
        if (strlen($digits) === 11) {
            return $this->isValidCpf($digits);
        }
        if (strlen($digits) === 14) {
            return $this->isValidCnpj($digits);
        }

        return false;
    }
}
