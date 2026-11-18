<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Models\User;

final readonly class AccountContext
{
    public function __construct(
        public User $user,
        public int $organizationId,
        public int $memberId,
        public int $ownerUserId,
        public string $role,
        public bool $allClients,
        public string $organizationName,
        public string $status,
        public string $planCode = InstallationPolicy::CODE,
    ) {
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    public function hasFullClientAccess(): bool
    {
        return $this->isOwner() || $this->allClients;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
