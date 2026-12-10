<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Database\ConnectionFactory;
use Bvlion\CadenceXs\Dating\DatingNotificationService;
use Bvlion\CadenceXs\Dating\DatingRepository;
use Bvlion\CadenceXs\Mail\HtmlToPdfConverter;
use Bvlion\CadenceXs\Mail\ImapMailbox;
use Bvlion\CadenceXs\Mail\MailProcessingHistoryRepository;
use Bvlion\CadenceXs\Mail\MailProcessingService;
use Bvlion\CadenceXs\Mail\MailRuleRepository;
use Bvlion\CadenceXs\Mail\MimeMessageDecoder;
use Bvlion\CadenceXs\Middleware\BearerTokenMiddleware;
use Bvlion\CadenceXs\Slack\SlackClient;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;

require_once __DIR__ . '/../vendor/autoload.php';
$shouldRegisterErrorHandlers = false;
$logger ??= require __DIR__ . '/logging.php';
$configuration = require __DIR__ . '/config.php';

$etcNotificationService = require __DIR__ . '/etc-notification.php';

$app = AppFactory::create();
$app->addRoutingMiddleware();

$databaseConfiguration = $configuration['database'];
$datingNotificationService = new DatingNotificationService(
    new DatingRepository(
        new ConnectionFactory(
            $databaseConfiguration['host'],
            $databaseConfiguration['port'],
            $databaseConfiguration['name'],
            $databaseConfiguration['user'],
            $databaseConfiguration['password'],
        ),
    ),
    new SlackClient(
        new Client(),
        $configuration['slack']['bot_token'],
    ),
    new DateTimeZone($configuration['app']['timezone']),
);
$imapConfiguration = $configuration['imap'];
$mailConnectionFactory = new ConnectionFactory(
    $databaseConfiguration['host'],
    $databaseConfiguration['port'],
    $databaseConfiguration['name'],
    $databaseConfiguration['user'],
    $databaseConfiguration['password'],
);
$mailProcessingService = new MailProcessingService(
    new MailRuleRepository($mailConnectionFactory),
    new ImapMailbox(
        $imapConfiguration['host'],
        (int) $imapConfiguration['port'],
        $imapConfiguration['username'],
        $imapConfiguration['password'],
        $logger,
    ),
    new MimeMessageDecoder(),
    new HtmlToPdfConverter(),
    new MailProcessingHistoryRepository($mailConnectionFactory),
    new SlackClient(
        new Client(),
        $configuration['slack']['bot_token'],
    ),
    hash(
        'sha256',
        $imapConfiguration['host']
        . "\0"
        . $imapConfiguration['username']
        . "\0INBOX",
    ),
    $logger,
);

$app
    ->post(
        '/api/mail/process',
        function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ) use ($mailProcessingService): ResponseInterface {
            $response->getBody()->write(
                json_encode(
                    $mailProcessingService->process(),
                    JSON_THROW_ON_ERROR,
                ),
            );

            return $response;
        },
    )
    ->add(
        new BearerTokenMiddleware(
            $configuration['bearer_token']['scheduler'],
            $app->getResponseFactory(),
        ),
    );

$app
    ->post(
        '/api/dating/notify',
        function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ) use ($datingNotificationService): ResponseInterface {
            $datingNotificationService->notify();

            return $response->withStatus(204);
        },
    )
    ->add(
        new BearerTokenMiddleware(
            $configuration['bearer_token']['scheduler'],
            $app->getResponseFactory(),
        ),
    );

$app
    ->post(
        '/api/etc/notify',
        function (
            ServerRequestInterface $request,
            ResponseInterface $response,
        ) use ($etcNotificationService): ResponseInterface {
            $result = $etcNotificationService->run();
            $response->getBody()->write(json_encode(['success' => $result['success']], JSON_THROW_ON_ERROR));

            return $response->withStatus($result['success'] ? 200 : 500);
        },
    )
    ->add(
        new BearerTokenMiddleware(
            $configuration['bearer_token']['scheduler'],
            $app->getResponseFactory(),
        ),
    );

$app->add(
    function (
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        return $handler
            ->handle($request)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    },
);

$errorMiddleware = $app->addErrorMiddleware(false, true, true, $logger);
$errorHandler = $errorMiddleware->getDefaultErrorHandler();
$errorHandler->forceContentType('application/json');

return $app;
