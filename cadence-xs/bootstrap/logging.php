<?php

declare(strict_types=1);

use Monolog\ErrorHandler;
use Monolog\Formatter\LineFormatter;
use Monolog\Formatter\RedactingFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Logger;

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$logTimezone = new DateTimeZone('Asia/Tokyo');
$logDirectory = dirname(__DIR__, 2) . '/cadence-xs-logs';
$handlers = [new ErrorLogHandler()];

if (PHP_SAPI === 'cli' && !in_array(ini_get('error_log'), ['', '/dev/stderr', 'php://stderr'], true)) {
    $handlers[] = new StreamHandler('php://stderr');
}

if (is_dir($logDirectory) || @mkdir($logDirectory, 0700) || is_dir($logDirectory)) {
    $handlers[] = new RotatingFileHandler(
        $logDirectory . '/error.log',
        filePermission: 0600,
        useLocking: true,
        timezone: $logTimezone,
    );

    $cutoff = (new DateTimeImmutable('today', $logTimezone))->modify('-29 days')->format('Y-m-d');
    $files = glob($logDirectory . '/error-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].log', GLOB_NOSORT);
    foreach ($files ?: [] as $file) {
        if (basename($file) < 'error-' . $cutoff . '.log') {
            @unlink($file);
        }
    }
} else {
    error_log('cadence-xs: could not create the private log directory.');
}

$formatter = new RedactingFormatter(
    new LineFormatter(ignoreEmptyContextAndExtra: true, includeStacktraces: true),
    patterns: [
        '#\bBearer\s+\K[A-Za-z0-9._~+/-]+=*#i',
        '~\bxox[a-z]-[a-z0-9-]+~i',
        '~https?://(?:[^/\s@]+@|files\.slack\.com/upload/[^\s"<>]+)~i',
        '~https?://[^\s"?<>]+\?\K[^\s"<>]+~i',
        '~\b[A-Z0-9_]*(?:PASSWORD|TOKEN)\s*=\s*\K[^\s|]+~i',
        '~\bEncountered [^\r\n]+ at \K\[[^\r\n]+\]~',
    ],
);
foreach ($handlers as $handler) {
    $handler->setFormatter($formatter);
}

$logger = new Logger('cadence-xs', [new WhatFailureGroupHandler($handlers)], timezone: $logTimezone);
if ($shouldRegisterErrorHandlers ?? true) {
    (new ErrorHandler($logger))
        ->captureStackTraces()
        ->registerErrorHandler(callPrevious: false)
        ->registerExceptionHandler()
        ->registerFatalHandler();
}

return $logger;
