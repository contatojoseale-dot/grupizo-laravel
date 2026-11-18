<?php

declare(strict_types=1);

namespace Tests\Unit\Groups;

use App\Domain\Groups\CommunityCreationService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class CommunityCreationServiceTest extends TestCase
{
    public function testImmediateConfirmationReturnsCreatedPayloadWithoutStatusLookup(): void
    {
        $key = str_repeat('a', 32);
        $payload = ['creationKey' => $key, 'communityName' => 'Comunidade Teste'];
        $posts = 0;
        $gets = 0;

        $service = new CommunityCreationService(
            static function () use (&$posts): array {
                $posts++;
                return ['status' => 'created', 'communityId' => '12345678@g.us'];
            },
            static function () use (&$gets): ?array {
                $gets++;
                return null;
            },
            new NullLogger(),
        );

        $result = $service->createAndConfirm('conn-primary', $payload);
        self::assertSame('12345678@g.us', $result['communityId']);
        self::assertSame(1, $posts);
        self::assertSame(0, $gets);
    }

    public function testLostResponseReconcilesViaStatusLookupAndPartialCreationStaysPending(): void
    {
        $key = str_repeat('b', 32);
        $payload = ['creationKey' => $key, 'communityName' => 'Comunidade Reconciliada'];
        $posts = 0;
        $gets = 0;

        $lostResponse = new CommunityCreationService(
            static function () use (&$posts): ?array {
                $posts++;
                throw new RuntimeException('Resposta perdida');
            },
            static function () use (&$gets): array {
                $gets++;
                return ['status' => 'created', 'communityId' => '87654321@g.us'];
            },
            new NullLogger(),
        );

        $reconciled = $lostResponse->createAndConfirm('conn-primary', $payload);
        self::assertSame('87654321@g.us', $reconciled['communityId']);
        self::assertSame(1, $posts);
        self::assertSame(1, $gets);

        $partial = new CommunityCreationService(
            static function () use (&$posts): array {
                $posts++;
                return ['status' => 'external_created', 'communityId' => null];
            },
            static function () use (&$gets): array {
                $gets++;
                return ['status' => 'external_created', 'externalCommunityId' => '23456789@g.us'];
            },
            new NullLogger(),
        );

        $pending = $partial->createAndConfirm('conn-primary', $payload);
        self::assertSame([
            'status' => 'pending_confirmation',
            'communityId' => null,
            'externalCommunityId' => '23456789@g.us',
        ], $pending);
        self::assertSame(2, $posts);
        self::assertSame(2, $gets);

        $unknown = new CommunityCreationService(
            static function () use (&$posts): ?array {
                $posts++;
                return null;
            },
            static function () use (&$gets): ?array {
                $gets++;
                throw new RuntimeException('GET indisponível');
            },
            new NullLogger(),
        );

        $uncertain = $unknown->createAndConfirm('conn-primary', $payload);
        self::assertSame([
            'status' => 'pending_confirmation',
            'communityId' => null,
            'externalCommunityId' => null,
        ], $uncertain);
        self::assertSame(3, $posts);
        self::assertSame(3, $gets);

        // Read-only inspectCreation never invokes the POST closure and preserves partial state as pending.
        self::assertSame('87654321@g.us', $lostResponse->inspectCreation('conn-primary', $key)['communityId']);
        self::assertSame('pending_confirmation', $partial->inspectCreation('conn-primary', $key)['status']);
        self::assertSame('23456789@g.us', $partial->inspectCreation('conn-primary', $key)['externalCommunityId']);
        self::assertSame(3, $posts);
        self::assertSame(6, $gets);
    }

    public function testInvalidConnectionOrCreationKeyThrowsInvalidArgumentException(): void
    {
        $service = new CommunityCreationService(
            static fn (): ?array => null,
            static fn (): ?array => null,
        );

        foreach ([
            ['', str_repeat('a', 32)],
            ['conn-primary', 'invalid-key'],
            ['conn-primary', str_repeat('A', 32)],
        ] as [$connectionId, $key]) {
            try {
                $service->createAndConfirm($connectionId, ['creationKey' => $key]);
                self::fail('Expected InvalidArgumentException in createAndConfirm.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                $service->inspectCreation($connectionId, $key);
                self::fail('Expected InvalidArgumentException in inspectCreation.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
