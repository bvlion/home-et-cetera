<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Migration\LegacyDataFileDecoder;
use PHPUnit\Framework\TestCase;

final class LegacyDataFileDecoderTest extends TestCase
{
    public function testDecodesAWellFormedRowListFile(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeRowListFile(
            'dating.json',
            '[{"id":1,"target_date":"0411","message":"Example."}]',
        );

        self::assertSame([], $result['errors']);
        self::assertSame(
            [['id' => 1, 'target_date' => '0411', 'message' => 'Example.']],
            $result['rows'],
        );
    }

    public function testRejectsATopLevelStringWithoutThrowing(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeRowListFile(
            'dating.json',
            '"not a list"',
        );

        self::assertNotEmpty($result['errors']);
        self::assertSame([], $result['rows']);
    }

    public function testRejectsATopLevelObjectForARowListFile(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeRowListFile(
            'dating.json',
            '{"id":1,"target_date":"0411","message":"Example."}',
        );

        self::assertNotEmpty($result['errors']);
        self::assertSame([], $result['rows']);
    }

    public function testRejectsScalarElementsWithinTheArray(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeRowListFile(
            'dating.json',
            '[{"id":1,"target_date":"0411","message":"Example."}, "oops", 42]',
        );

        self::assertCount(2, $result['errors']);
        self::assertCount(1, $result['rows']);
    }

    public function testMissingRequiredKeyIsStillARowNotAnError(): void
    {
        // 必須キーの検証は構造のデコード後、LegacyDataImporter::resolve() で行う。
        $result = (new LegacyDataFileDecoder())->decodeRowListFile(
            'dating.json',
            '[{"id":1,"message":"Example."}]',
        );

        self::assertSame([], $result['errors']);
        self::assertSame([['id' => 1, 'message' => 'Example.']], $result['rows']);
        self::assertArrayNotHasKey('target_date', $result['rows'][0]);
    }

    public function testDecodesAWellFormedObjectFile(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeObjectFile(
            'channel_map.json',
            '{"example-channel":"C0000000000"}',
        );

        self::assertSame([], $result['errors']);
        self::assertSame(
            ['example-channel' => 'C0000000000'],
            $result['data'],
        );
    }

    public function testAcceptsAnEmptyObjectFile(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeObjectFile(
            'channel_map.json',
            '{}',
        );

        self::assertSame([], $result['errors']);
        self::assertSame([], $result['data']);
    }

    public function testRejectsATopLevelArrayForAnObjectFile(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeObjectFile(
            'migration-settings.json',
            '["a", "b"]',
        );

        self::assertNotEmpty($result['errors']);
        self::assertSame([], $result['data']);
    }

    public function testRejectsAnEmptyArrayAsAnObjectFile(): void
    {
        // 連想配列へ変換すると [] と {} を区別できないため、デコード時に [] を拒否することを確認する。
        $result = (new LegacyDataFileDecoder())->decodeObjectFile(
            'channel_map.json',
            '[]',
        );

        self::assertNotEmpty($result['errors']);
        self::assertSame([], $result['data']);
    }

    public function testRejectsInvalidJsonWithoutThrowing(): void
    {
        $result = (new LegacyDataFileDecoder())->decodeObjectFile(
            'migration-settings.json',
            '{not valid json',
        );

        self::assertNotEmpty($result['errors']);
        self::assertSame([], $result['data']);
    }
}
