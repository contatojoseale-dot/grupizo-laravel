<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Domain\Groups\CommunityImportService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class CommunityImportServiceTest extends TestCase
{
    public function testConfirmRemoteStepsRequiresIntegralConfirmationAndValidInvite(): void
    {
        $reserved = ['community_id' => '12345678@g.us'];
        $updates = 0;
        $invites = 0;

        $complete = new CommunityImportService(
            static function () use (&$updates): array {
                $updates++;
                return ['communityId' => '12345678@g.us', 'warnings' => []];
            },
            static function () use (&$invites): array {
                $invites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
            logger: new NullLogger(),
        );

        self::assertSame(
            ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'],
            $complete->confirmRemoteSteps($reserved),
        );
        self::assertSame(1, $updates);
        self::assertSame(1, $invites);

        foreach ([
            null,
            ['communityId' => '99999999@g.us'],
            ['communityId' => '12345678@g.us', 'warnings' => ['picture_failed']],
        ] as $partialReply) {
            $partial = new CommunityImportService(
                static function () use (&$updates, $partialReply): ?array {
                    $updates++;
                    return $partialReply;
                },
                static function () use (&$invites): array {
                    $invites++;
                    return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
                },
                logger: new NullLogger(),
            );

            try {
                $partial->confirmRemoteSteps($reserved);
                self::fail('Expected RuntimeException on partial update reply.');
            } catch (RuntimeException) {
                self::addToAssertionCount(1);
            }
        }

        // Partial update replies must never trigger the invite fetch step.
        self::assertSame(1, $invites);

        $missingInvite = new CommunityImportService(
            static fn (): array => ['communityId' => '12345678@g.us', 'warnings' => []],
            static fn (): array => ['inviteUrl' => 'https://evil.example/Abcdefgh123'],
        );

        try {
            $missingInvite->confirmRemoteSteps($reserved);
            self::fail('Expected RuntimeException on invalid or missing invite URL.');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }
    }

    public function testDurableStatusReconcilesLostResponseAndInspectNeverMutates(): void
    {
        $durableReserved = [
            'community_id' => '12345678@g.us',
            'creation_key' => str_repeat('a', 32),
        ];
        $updates = 0;
        $statuses = 0;
        $invites = 0;

        $lostResponse = new CommunityImportService(
            static function () use (&$updates): never {
                $updates++;
                throw new RuntimeException('Resposta perdida após atualização remota.');
            },
            static function () use (&$invites): array {
                $invites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
            static function () use (&$statuses): array {
                $statuses++;
                return ['status' => 'completed', 'communityId' => '12345678@g.us', 'warnings' => []];
            },
            logger: new NullLogger(),
        );

        self::assertSame(
            ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'],
            $lostResponse->confirmRemoteSteps($durableReserved),
        );
        self::assertSame(1, $updates);
        self::assertSame(1, $statuses);
        self::assertSame(1, $invites);

        $uncertainStatus = new CommunityImportService(
            static fn (): array => ['status' => 'uncertain', 'communityId' => '12345678@g.us'],
            static function () use (&$invites): array {
                $invites++;
                return ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'];
            },
            static fn (): array => ['status' => 'uncertain', 'communityId' => '12345678@g.us'],
            logger: new NullLogger(),
        );

        try {
            $uncertainStatus->confirmRemoteSteps($durableReserved);
            self::fail('Expected RuntimeException on uncertain import status.');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(1, $invites);

        // Read-only reconciliation never invokes update closure and distinguishes confirmed, pending_confirmation, and not_started.
        $readOnlyUpdates = 0;
        $readOnlyStatuses = 0;
        $readOnly = new CommunityImportService(
            static function () use (&$readOnlyUpdates): array {
                $readOnlyUpdates++;
                throw new RuntimeException('Consulta iniciou atualização remota.');
            },
            static fn (): array => ['inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'],
            static function () use (&$readOnlyStatuses): array {
                $readOnlyStatuses++;
                return ['status' => 'completed', 'communityId' => '12345678@g.us', 'warnings' => []];
            },
        );

        self::assertSame(
            ['status' => 'confirmed', 'inviteUrl' => 'https://chat.whatsapp.com/Abcdefgh123'],
            $readOnly->inspectRemoteSteps($durableReserved),
        );
        self::assertSame(0, $readOnlyUpdates);
        self::assertSame(1, $readOnlyStatuses);

        $notStarted = new CommunityImportService(
            static fn (): ?array => null,
            static fn (): ?array => null,
            static fn (): ?array => null,
            static fn (): bool => true,
        );
        self::assertSame(['status' => 'not_started'], $notStarted->inspectRemoteSteps($durableReserved));

        $pendingInvite = new CommunityImportService(
            static fn (): ?array => null,
            static fn (): ?array => null,
            static fn (): array => ['status' => 'completed', 'communityId' => '12345678@g.us', 'warnings' => []],
        );
        self::assertSame(['status' => 'pending_confirmation'], $pendingInvite->inspectRemoteSteps($durableReserved));
    }

    public function testInvalidCommunityIdOrCreationKeyThrowsInvalidArgumentException(): void
    {
        $service = new CommunityImportService(
            static fn (): ?array => null,
            static fn (): ?array => null,
            static fn (): ?array => null,
        );

        foreach ([
            ['community_id' => 'invalid', 'creation_key' => str_repeat('a', 32)],
            ['community_id' => '12345678@g.us', 'creation_key' => 'short'],
        ] as $invalid) {
            try {
                $service->confirmRemoteSteps($invalid);
                self::fail('Expected InvalidArgumentException in confirmRemoteSteps.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                $service->inspectRemoteSteps($invalid);
                self::fail('Expected InvalidArgumentException in inspectRemoteSteps.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
