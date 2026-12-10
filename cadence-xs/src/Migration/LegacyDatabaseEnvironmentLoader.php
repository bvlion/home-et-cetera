<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Migration;

use Dotenv\Dotenv;
use RuntimeException;
use Throwable;

final class LegacyDatabaseEnvironmentLoader
{
    private const REQUIRED_KEYS = [
        'LEGACY_DB_HOST',
        'LEGACY_DB_PORT',
        'LEGACY_DB_NAME',
        'LEGACY_DB_USER',
        'LEGACY_DB_PASSWORD',
    ];

    /**
     * 移行元の接続設定は指定ファイルからだけ読み込む。Dotenv::parse() はプロセス環境を書き換えず、
     * ファイルにない変数を $_ENV、$_SERVER、getenv() から補完しない。
     *
     * @return array{
     *     host: string,
     *     port: string,
     *     name: string,
     *     user: string,
     *     password: string
     * }
     */
    public function load(string $envFilePath): array
    {
        if (!is_file($envFilePath) || !is_readable($envFilePath)) {
            throw new RuntimeException(
                'Legacy database environment file could not be read.',
            );
        }

        $contents = file_get_contents($envFilePath);

        if ($contents === false) {
            throw new RuntimeException(
                'Legacy database environment file could not be read.',
            );
        }

        try {
            $values = Dotenv::parse($contents);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Legacy database environment file could not be parsed.',
                previous: $exception,
            );
        }

        $missingKeys = [];

        foreach (self::REQUIRED_KEYS as $key) {
            if (!isset($values[$key]) || $values[$key] === '') {
                $missingKeys[] = $key;
            }
        }

        if ($missingKeys !== []) {
            throw new RuntimeException(sprintf(
                'Legacy database environment file is missing: %s.',
                implode(', ', $missingKeys),
            ));
        }

        return [
            'host' => $values['LEGACY_DB_HOST'],
            'port' => $values['LEGACY_DB_PORT'],
            'name' => $values['LEGACY_DB_NAME'],
            'user' => $values['LEGACY_DB_USER'],
            'password' => $values['LEGACY_DB_PASSWORD'],
        ];
    }
}
