<?php

declare(strict_types=1);

namespace Tests\Unit\Contacts;

use App\Domain\Contacts\ContactCsvParser;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class ContactCsvParserTest extends TestCase
{
    public function testParsesSemicolonAndCommaSeparatedFilesSkippingHeaderRow(): void
    {
        $semicolon = $this->stream("Nome;Telefone\nAna Silva;+55 11 99999-1111\n;5511999992222\n");
        try {
            self::assertSame([
                ['name' => 'Ana Silva', 'phone' => '+55 11 99999-1111'],
                ['name' => '', 'phone' => '5511999992222'],
            ], ContactCsvParser::parse($semicolon));
        } finally {
            fclose($semicolon);
        }

        $commaSingleColumn = $this->stream("Phone\n5511999993333\n  5511999994444  \n\n");
        try {
            self::assertSame([
                ['name' => null, 'phone' => '5511999993333'],
                ['name' => null, 'phone' => '5511999994444'],
            ], ContactCsvParser::parse($commaSingleColumn));
        } finally {
            fclose($commaSingleColumn);
        }

        $noHeader = $this->stream("Carlos,5521988887777\n");
        try {
            self::assertSame([
                ['name' => 'Carlos', 'phone' => '5521988887777'],
            ], ContactCsvParser::parse($noHeader));
        } finally {
            fclose($noHeader);
        }
    }

    public function testRejectsInvalidStreamAndBounds(): void
    {
        try {
            ContactCsvParser::parse('not-a-stream');
            self::fail('Expected InvalidArgumentException for non-resource handle.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $stream = $this->stream("5511999991111\n");
        try {
            $this->expectException(InvalidArgumentException::class);
            ContactCsvParser::parse($stream, 0);
        } finally {
            fclose($stream);
        }
    }

    public function testRejectsEmptyCsvWithTranslatedMessage(): void
    {
        $stream = $this->stream("Nome,Telefone\n,\n");
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage((string) __('contacts.errors.csv_empty'));
            ContactCsvParser::parse($stream);
        } finally {
            fclose($stream);
        }
    }

    public function testRejectsCsvExceedingMaxRowsWithTranslatedMessage(): void
    {
        $withHeader = $this->stream("Nome,Celular\nA,5511999990001\nB,5511999990002\nC,5511999990003\n");
        try {
            ContactCsvParser::parse($withHeader, 2);
            self::fail('Expected LogicException when rows exceed maxRows.');
        } catch (LogicException $exception) {
            self::assertSame((string) __('contacts.errors.csv_limit'), $exception->getMessage());
        } finally {
            fclose($withHeader);
        }

        $blankLinesExceedingLimit = $this->stream("\n\n\n5511999990001\n");
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage((string) __('contacts.errors.csv_limit'));
            ContactCsvParser::parse($blankLinesExceedingLimit, 2);
        } finally {
            fclose($blankLinesExceedingLimit);
        }
    }

    /**
     * @return resource
     */
    private function stream(string $contents)
    {
        $handle = fopen('php://memory', 'r+b');
        self::assertIsResource($handle);
        fwrite($handle, $contents);
        rewind($handle);

        return $handle;
    }
}
