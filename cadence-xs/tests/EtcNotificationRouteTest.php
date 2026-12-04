<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class EtcNotificationRouteTest extends TestCase
{
    public function testEtcNotificationRouteRequiresSchedulerToken(): void
    {
        /** @var App<null> $app */
        $app = require __DIR__ . '/../bootstrap/app.php';
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/etc/notify');

        $response = $app->handle($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
    }
}
