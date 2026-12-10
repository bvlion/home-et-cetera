<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Database\ConnectionFactory;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseConnectionTest extends TestCase
{
    public function testConnectionFailureRetainsTheCauseAndUsesAGenericWrapper(): void
    {
        $configurationValues = [
            '127.0.0.1',
            '1',
            'example_database',
            'example_database_user',
            'example_database_password',
        ];
        $connectionFactory = new ConnectionFactory(
            ...$configurationValues,
        );

        try {
            $connectionFactory->create();
            self::fail('データベース接続が失敗しませんでした。');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Database connection failed.',
                $exception->getMessage(),
            );
            self::assertInstanceOf(PDOException::class, $exception->getPrevious());

            foreach ($configurationValues as $configurationValue) {
                self::assertStringNotContainsString(
                    $configurationValue,
                    $exception->getMessage(),
                );
            }
        }
    }
}
