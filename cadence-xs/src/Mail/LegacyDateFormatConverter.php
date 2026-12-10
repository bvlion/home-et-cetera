<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Mail;

use DateTimeImmutable;
use RuntimeException;

/**
 * BvlionBatch4の prefix_format はApache CommonsのFastDateFormat（java.text.SimpleDateFormat互換）に従う。
 * PHPの書式では同じ意味でも指定文字が異なり、ゼロ埋めなしの分・秒を表せないため、トークンごとに整形する。
 *
 * 旧Slack表示名に必要な年月日時分秒とリテラルだけに対応する。未対応のトークンは、
 * 誤った日時がSlackへ投稿されるのを防ぐため例外にする。
 */
final class LegacyDateFormatConverter
{
    public function format(DateTimeImmutable $date, string $legacyFormat): string
    {
        $characters = mb_str_split($legacyFormat, 1, 'UTF-8');
        $length = count($characters);
        $result = '';
        $index = 0;

        while ($index < $length) {
            $character = $characters[$index];

            if ($character === "'") {
                [$literal, $index] = $this->readQuotedLiteral(
                    $characters,
                    $index,
                );
                $result .= $literal;

                continue;
            }

            if ($this->isAsciiLetter($character)) {
                $runStart = $index;

                while (
                    $index < $length
                    && $characters[$index] === $character
                ) {
                    $index++;
                }

                $result .= $this->formatToken(
                    $date,
                    $character,
                    $index - $runStart,
                );

                continue;
            }

            $result .= $character;
            $index++;
        }

        return $result;
    }

    private function formatToken(
        DateTimeImmutable $date,
        string $character,
        int $count,
    ): string {
        return match ($character) {
            'y' => $count === 2
                ? $date->format('y')
                : $this->formatNumber((int) $date->format('Y'), $count),
            'M' => $count >= 3
                ? throw new RuntimeException(
                    'prefix_format uses an unsupported month token.',
                )
                : $this->formatNumber((int) $date->format('n'), $count),
            'd' => $this->formatNumber((int) $date->format('j'), $count),
            'H' => $this->formatNumber((int) $date->format('G'), $count),
            'h' => $this->formatNumber((int) $date->format('g'), $count),
            'm' => $this->formatNumber((int) $date->format('i'), $count),
            's' => $this->formatNumber((int) $date->format('s'), $count),
            default => throw new RuntimeException(sprintf(
                'prefix_format uses an unsupported token: %s.',
                $character,
            )),
        };
    }

    /**
     * FastDateFormatのNumber規則では、同じ書式文字の連続数を最小桁数とする。
     * 例えば日付の5日を「ddd」で指定すると「005」になる。
     */
    private function formatNumber(int $value, int $count): string
    {
        return $count === 1 ? (string) $value : sprintf('%0' . $count . 'd', $value);
    }

    /**
     * @param list<string> $characters
     * @return array{0: string, 1: int}
     */
    private function readQuotedLiteral(array $characters, int $index): array
    {
        $length = count($characters);
        $index++;

        if ($index < $length && $characters[$index] === "'") {
            return ["'", $index + 1];
        }

        $literal = '';

        while ($index < $length && $characters[$index] !== "'") {
            $literal .= $characters[$index];
            $index++;
        }

        if ($index >= $length) {
            throw new RuntimeException(
                'prefix_format contains an unterminated quoted literal.',
            );
        }

        return [$literal, $index + 1];
    }

    private function isAsciiLetter(string $character): bool
    {
        return preg_match('/^[A-Za-z]$/', $character) === 1;
    }
}
