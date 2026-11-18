<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp\Contracts;

interface CommunityPermissionGuardInterface
{
    public function hasBlockingJid(string $communityId): bool;
}
