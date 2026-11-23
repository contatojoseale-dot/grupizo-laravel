<?php

declare(strict_types=1);

namespace Tests\Unit\Email;

use App\Domain\Email\EmailSmtpEnvelope;
use PHPUnit\Framework\TestCase;

final class EmailSmtpEnvelopeTest extends TestCase
{
    public function testComposesPlainTextAndHtmlWithoutOpeningATransport(): void
    {
        $mail = (new EmailSmtpEnvelope())->compose('sender@example.test', 'Grupizo', 'help@example.test', [
            'to' => 'pessoa@example.test',
            'subject' => 'Confirmação',
            'text' => 'Mensagem em texto.',
            'html' => '<p>Mensagem em HTML.</p>',
        ]);

        self::assertSame('sender@example.test', $mail->getFrom()[0]->getAddress());
        self::assertSame('Grupizo', $mail->getFrom()[0]->getName());
        self::assertSame('pessoa@example.test', $mail->getTo()[0]->getAddress());
        self::assertSame('help@example.test', $mail->getReplyTo()[0]->getAddress());
        self::assertSame('Confirmação', $mail->getSubject());
        self::assertStringContainsString('multipart/alternative', $mail->toString());
    }

    public function testOmitsOptionalHeadersAndSectionsForPlainText(): void
    {
        $mail = (new EmailSmtpEnvelope())->compose('sender@example.test', '', '', [
            'to' => 'pessoa@example.test',
            'subject' => 'Mensagem',
            'text' => 'Corpo original',
            'html' => null,
        ]);

        self::assertSame([], $mail->getReplyTo());
        self::assertNull($mail->getHtmlBody());
        self::assertSame('Corpo original', $mail->getTextBody());
        self::assertStringContainsString('Content-Type: text/plain', $mail->toString());
    }
}
