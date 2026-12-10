<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Migration;

use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;

final class LegacyDataFileDecoder
{
    /**
     * dating.json や mail_api.json のようなオブジェクトの配列を受け付ける。
     * 不正な入力は例外を投げず、検証エラーとして返す。
     *
     * @return array{errors: list<string>, rows: list<array<string, mixed>>}
     */
    public function decodeRowListFile(string $label, string $json, LoggerInterface $logger = new NullLogger()): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $logger->error('Legacy JSON could not be decoded.', ['file' => $label, 'exception' => $exception]);
            return [
                'errors' => [sprintf('%s: must be valid JSON.', $label)],
                'rows' => [],
            ];
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [
                'errors' => [sprintf('%s: must be a JSON array.', $label)],
                'rows' => [],
            ];
        }

        $errors = [];
        $rows = [];

        foreach ($decoded as $index => $row) {
            if (!is_array($row) || array_is_list($row)) {
                $errors[] = sprintf(
                    '%s[%d]: must be a JSON object.',
                    $label,
                    $index,
                );

                continue;
            }

            $rows[] = $row;
        }

        return ['errors' => $errors, 'rows' => $rows];
    }

    /**
     * migration-settings.json や channel_map.json のような単一のオブジェクトを受け付ける。
     * 空のオブジェクト {} と空の配列 [] を区別するため、最初は連想配列に変換せずにデコードする。
     * 不正な入力は例外を投げず、検証エラーとして返す。
     *
     * @return array{errors: list<string>, data: array<string, mixed>}
     */
    public function decodeObjectFile(string $label, string $json, LoggerInterface $logger = new NullLogger()): array
    {
        try {
            $decoded = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $logger->error('Legacy JSON could not be decoded.', ['file' => $label, 'exception' => $exception]);
            return [
                'errors' => [sprintf('%s: must be valid JSON.', $label)],
                'data' => [],
            ];
        }

        if (!$decoded instanceof stdClass) {
            return [
                'errors' => [sprintf('%s: must be a JSON object.', $label)],
                'data' => [],
            ];
        }

        return ['errors' => [], 'data' => (array) $decoded];
    }
}
