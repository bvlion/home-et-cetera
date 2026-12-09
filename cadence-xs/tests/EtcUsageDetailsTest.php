<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Etc\EtcUsageDetails;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class EtcUsageDetailsTest extends TestCase
{
    public function testReadsJapaneseInterchangeNamesFromShiftJisCsv(): void
    {
        $csv = file_get_contents(__DIR__ . '/fixtures/etc-usage.csv');
        $shiftJisCsv = mb_convert_encoding(str_replace("\n", "\r\n", $csv), 'SJIS', 'UTF-8');
        self::assertStringContainsString("\x81\x5C", $shiftJisCsv);

        $rows = EtcUsageDetails::parse($shiftJisCsv);
        self::assertCount(3, $rows);
        self::assertSame('架空―入口', $rows[0][4]);
        self::assertSame('架空出口', $rows[0][5]);
        self::assertSame('架空,出口', $rows[2][5]);
        self::assertSame(['', ''], [$rows[1][4], $rows[2][4]]);
        self::assertSame(['', ''], [$rows[1][8], $rows[2][8]]);
    }

    public function testFormatsAndHashesEachUsageDetail(): void
    {
        $csv = file_get_contents(__DIR__ . '/fixtures/etc-usage.csv');
        $rows = EtcUsageDetails::parse(mb_convert_encoding($csv, 'SJIS', 'UTF-8'));
        $expectedDetails = json_decode(
            file_get_contents(__DIR__ . '/fixtures/etc-usage-details.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertCount(count($expectedDetails), $rows);
        foreach (array_values($expectedDetails) as $index => $detail) {
            self::assertSame([
                'latestHash' => hash('sha256', $detail),
                'hasStateMatch' => false,
                'details' => $detail,
            ], EtcUsageDetails::difference([$rows[$index]], str_repeat('0', 64)));
        }
    }

    public function testRejectsInvalidShiftJisBytes(): void
    {
        $csv = file_get_contents(__DIR__ . '/fixtures/etc-usage.csv');
        $shiftJisCsv = mb_convert_encoding($csv, 'SJIS', 'UTF-8') . "\x81";

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('利用明細CSVをShift_JISとして読み取れませんでした。');
        EtcUsageDetails::parse($shiftJisCsv);
    }

    public function testRejectsUnexpectedHeaderEvenWithFifteenColumns(): void
    {
        $csv = file_get_contents(__DIR__ . '/fixtures/etc-usage.csv');
        $csv = str_replace('備考', '別項目', $csv);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('利用明細CSVの見出しが確認済みの形式と一致しません。');
        EtcUsageDetails::parse(mb_convert_encoding($csv, 'SJIS', 'UTF-8'));
    }

    public static function invalidUsageRows(): array
    {
        $row = ['2026/01/01', '12:00', '2026/01/01', '13:00', '', '', '', '', '', '', '', '', '', '', ''];
        return [
            'fourteen columns' => [array_slice($row, 0, 14)],
            'sixteen columns' => [[...$row, '']],
            'blank exit date' => [array_replace($row, [2 => ''])],
            'quoted empty exit date' => [array_replace($row, [2 => '""'])],
            'blank exit time' => [array_replace($row, [3 => ''])],
            'quoted empty exit time' => [array_replace($row, [3 => '""'])],
        ];
    }

    #[DataProvider('invalidUsageRows')]
    public function testRejectsInvalidColumnCountOrMissingExitDateTime(array $row): void
    {
        $csv = file_get_contents(__DIR__ . '/fixtures/etc-usage.csv');
        [$header] = explode("\n", $csv, 2);
        $csv = $header . "\n" . implode(',', $row) . "\n";

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('利用明細CSVの明細行の列数または必須項目が正しくありません。');
        EtcUsageDetails::parse(mb_convert_encoding($csv, 'SJIS', 'UTF-8'));
    }
}
