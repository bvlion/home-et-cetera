<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Etc;

use UnexpectedValueException;

final class EtcUsageDetails
{
    /** @return list<list<string>> */
    public static function parse(string $csv): array
    {
        if (!mb_check_encoding($csv, 'SJIS')) {
            throw new UnexpectedValueException('利用明細CSVをShift_JISとして読み取れませんでした。');
        }

        $csv = mb_convert_encoding($csv, 'UTF-8', 'SJIS');
        $expectedHeader = [
            '利用年月日（自）', '時分（自）', '利用年月日（至）', '時分（至）', '利用ＩＣ（自）', '利用ＩＣ（至）',
            '割引前料金', 'ＥＴＣ割引額', '通行料金', '還元額適用料金', '後納料金', '車種', '車両番号', 'ＥＴＣカード番号', '備考',
        ];
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            throw new UnexpectedValueException('利用明細CSVの読み取りを開始できませんでした。');
        }
        try {
            if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
                throw new UnexpectedValueException('利用明細CSVの読み取りを開始できませんでした。');
            }
            if (fgetcsv($stream, escape: '') !== $expectedHeader) {
                throw new UnexpectedValueException('利用明細CSVの見出しが確認済みの形式と一致しません。');
            }

            $rows = [];
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                if (count($row) !== count($expectedHeader) || $row[2] === '' || $row[3] === '') {
                    throw new UnexpectedValueException('利用明細CSVの明細行の列数または必須項目が正しくありません。');
                }
                $rows[] = $row;
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param list<list<string>> $rows
     * @return array{latestHash: ?string, hasStateMatch: bool, details: string}
     */
    public static function difference(
        array $rows,
        string $savedHash,
    ): array {
        $newDetails = [];
        $latestHash = null;
        $hasStateMatch = false;
        foreach (array_reverse($rows) as $row) {
            $entry = $row[0] !== '' && $row[1] !== '' ? $row[0] . ' ' . $row[1] : '';
            $exit = $row[2] . ' ' . $row[3];
            $amount = $row[8] === '' ? '' : preg_replace('/(\d)(?=(\d{3})+(?!\d))/', '$1,', $row[8]) . ' 円';
            $entryInterchange = $row[4] === '' ? '' : ' = ' . $row[4];
            $exitInterchange = $row[5] === '' ? '' : ' = ' . $row[5];
            $detail = '入: ' . $entry . $entryInterchange . "\n"
                . '出: ' . $exit . $exitInterchange . "\n"
                . '暫定金額: ' . $amount . "\n";
            $hash = hash('sha256', $detail);
            if ($hash === $savedHash) {
                $hasStateMatch = true;
                break;
            }
            $latestHash ??= $hash;
            $newDetails[] = $detail;
        }
        return [
            'latestHash' => $latestHash,
            'hasStateMatch' => $hasStateMatch,
            'details' => implode("\n\n", $newDetails),
        ];
    }
}
