<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\TestCase;

final class UserModelTest extends TestCase
{
    public function testUserModelUsesPasswordHashColumnAndHidesSensitiveAttributes(): void
    {
        $user = new User();

        self::assertSame('password_hash', $user->getAuthPasswordName());
        self::assertContains('password_hash', $user->getHidden());
        self::assertContains('document_encrypted', $user->getHidden());
        self::assertContains('totp_secret_ciphertext', $user->getHidden());
    }
}
