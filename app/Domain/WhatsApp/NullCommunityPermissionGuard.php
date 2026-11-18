<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

use App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface;

final class NullCommunityPermissionGuard implements CommunityPermissionGuardInterface
{
    public function hasBlockingJid(string $communityId): bool
    {
        return false;
    }
}
