<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DatingNotificationRouteTest extends TestCase
{
    public function testDatingNotificationRouteRequiresAuthentication(): void
    {
        /** @var App<null> $app */
        $app = require __DIR__ . '/../bootstrap/app.php';
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/api/dating/notify',
        );

        $response = $app->handle($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            'Bearer',
            $response->getHeaderLine('WWW-Authenticate'),
        );
    }

    public function testSlimLogsTheCauseAndTraceWithoutSendingThemInTheResponse(): void
    {
        $logHandler = new TestHandler();
        $logger = new Logger('test', [$logHandler]);
        /** @var App<null> $app */
        $app = require __DIR__ . '/../bootstrap/app.php';
        $app->get('/example-error', static function (): never {
            throw new RuntimeException('Example wrapper.', previous: new \LogicException('Example original error.'));
        });
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/example-error');

        $response = $app->handle($request);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['message' => 'Slim Application Error'], json_decode((string) $response->getBody(), true));
        $records = $logHandler->getRecords();
        self::assertCount(1, $records);
        self::assertStringContainsString('Example original error.', $records[0]->message);
        self::assertStringContainsString('Trace:', $records[0]->message);
        self::assertStringContainsString('DatingNotificationRouteTest.php', $records[0]->message);
    }
}
