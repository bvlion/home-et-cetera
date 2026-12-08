<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Etc\EtcUsageDetails;
use PHPUnit\Framework\TestCase;

final class EtcUsageDetailsTest extends TestCase
{
    public function testMatchesRubyDetailBytesAndHashes(): void
    {
        // The expected text and hashes come from scraper.rb at 910e583e5676c7bc02edec243531ea5ee27a5cef (Ruby 3.1.7).
        $fixture = json_decode(
            file_get_contents(__DIR__ . '/fixtures/etc-usage-details.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        // mbstring encodes U+2015 as Shift_JIS 0x815C; Ruby decodes those bytes as U+2014.
        $rows = EtcUsageDetails::parse(mb_convert_encoding($fixture['csv'], 'SJIS', 'UTF-8'));
        $expectedDetails = array_values($fixture['details']);
        self::assertCount(count($expectedDetails), $rows);
        foreach ($expectedDetails as $index => $detail) {
            self::assertSame([
                'latestHash' => $detail['hash'],
                'hasStateMatch' => false,
                'details' => $detail['text'],
            ], EtcUsageDetails::difference([$rows[$index]], str_repeat('0', 64)));
        }
    }
}
