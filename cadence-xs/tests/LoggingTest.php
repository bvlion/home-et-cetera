<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class LoggingTest extends TestCase
{
    public function testWritesBothLogsAndCliErrorWithTraceAndRetainsThirtyCalendarDays(): void
    {
        $temporaryDirectory = sys_get_temp_dir() . '/cadence-xs-logging-' . bin2hex(random_bytes(8));
        $bootstrapDirectory = $temporaryDirectory . '/cadence-xs/bootstrap';
        $logDirectory = $temporaryDirectory . '/cadence-xs-logs';
        $standardLog = $temporaryDirectory . '/php-error.log';
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Tokyo'));
        $dailyLog = $logDirectory . '/error-' . $today->format('Y-m-d') . '.log';
        $retainedLog = $logDirectory . '/error-' . $today->modify('-29 days')->format('Y-m-d') . '.log';
        $expiredLog = $logDirectory . '/error-' . $today->modify('-30 days')->format('Y-m-d') . '.log';

        mkdir($bootstrapDirectory, 0700, true);
        mkdir($logDirectory, 0700);
        copy(__DIR__ . '/../bootstrap/logging.php', $bootstrapDirectory . '/logging.php');
        file_put_contents($expiredLog, 'example expired log');
        file_put_contents($retainedLog, 'example retained log');

        try {
            $program = <<<'PHP'
                require $argv[1];
                require $argv[2];
                (static function (string $password): never {
                    throw new RuntimeException(
                        'Example wrapper.',
                        previous: new LogicException(
                            'Example original failure. Bearer example-oauth-token '
                            . 'https://files.slack.com/upload/v1/example-signed-path '
                            . 'https://images.example.test/image.png?key=example-url-secret',
                        ),
                    );
                })('example-trace-password');
                PHP;
            $process = proc_open(
                [
                    PHP_BINARY,
                    '-d', 'error_log=' . $standardLog,
                    '-d', 'zend.exception_ignore_args=0',
                    '-r', $program, '--',
                    dirname(__DIR__) . '/vendor/autoload.php',
                    $bootstrapDirectory . '/logging.php',
                ],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $standardOutput = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $standardError = stream_get_contents($pipes[2]);
            fclose($pipes[2]);

            self::assertSame(255, proc_close($process));
            self::assertSame('', $standardOutput);
            foreach ([$standardError, file_get_contents($standardLog), file_get_contents($dailyLog)] as $log) {
                self::assertIsString($log);
                self::assertStringContainsString('Example original failure.', $log);
                self::assertStringContainsString('Command line code', $log);
                self::assertStringContainsString('#0', $log);
                self::assertStringNotContainsString('example-oauth-token', $log);
                self::assertStringNotContainsString('example-signed-path', $log);
                self::assertStringNotContainsString('example-url-secret', $log);
                self::assertStringNotContainsString('example-trace-password', $log);
            }
            self::assertSame(0600, fileperms($dailyLog) & 0777);
            self::assertSame('example retained log', file_get_contents($retainedLog));
            self::assertFileDoesNotExist($expiredLog);
        } finally {
            $files = [$expiredLog, $retainedLog, $dailyLog, $standardLog, $bootstrapDirectory . '/logging.php'];
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($bootstrapDirectory);
            rmdir(dirname($bootstrapDirectory));
            rmdir($logDirectory);
            rmdir($temporaryDirectory);
        }
    }
}
