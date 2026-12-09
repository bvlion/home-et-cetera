<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Slack;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class SlackClient
{
    private const ENDPOINT = 'https://slack.com/api/chat.postMessage';
    private const UPLOAD_URL_ENDPOINT
        = 'https://slack.com/api/files.getUploadURLExternal';
    private const COMPLETE_UPLOAD_ENDPOINT
        = 'https://slack.com/api/files.completeUploadExternal';
    private const TIMEOUT_SECONDS = 10.0;
    private const SAFE_API_ERRORS = [
        'access_denied',
        'account_inactive',
        'blocked_file_type',
        'channel_not_found',
        'fatal_error',
        'file_not_found',
        'file_type_not_allowed',
        'file_update_failed',
        'file_uploads_except_images_disabled',
        'internal_error',
        'invalid_arguments',
        'invalid_auth',
        'invalid_channel',
        'is_archived',
        'message_limit_exceeded',
        'missing_argument',
        'missing_scope',
        'msg_too_long',
        'no_permission',
        'no_text',
        'not_allowed_token_type',
        'not_authed',
        'not_in_channel',
        'rate_limited',
        'ratelimited',
        'request_timeout',
        'restricted_action',
        'service_unavailable',
        'storage_limit_reached',
        'token_expired',
        'token_revoked',
    ];

    public function __construct(
        private ClientInterface $httpClient,
        private string $botToken,
    ) {
    }

    public function postMessage(string $channelId, string $message): string
    {
        return $this->send([
            'channel' => $channelId,
            'text' => $message,
        ]);
    }

    /**
     * Same as postMessage(), but overrides the Bot's display name and
     * icon for this single post via chat:write.customize.
     */
    public function postCustomMessage(
        string $channelId,
        string $message,
        string $username,
        string $iconUrl,
    ): string {
        return $this->send([
            'channel' => $channelId,
            'text' => $message,
            'username' => $username,
            'icon_url' => $iconUrl,
        ]);
    }

    /**
     * Uploads a PDF via Slack's current three-step file upload flow
     * (files.getUploadURLExternal, an upload POST, then
     * files.completeUploadExternal) and shares it to the channel with
     * the customized display identity. Unlike postMessage()/
     * postCustomMessage(), the response to this flow never contains a
     * message timestamp, so the returned value is the Slack file ID,
     * which the caller can use in its place to prevent double
     * posting.
     */
    public function postPdfFile(
        string $channelId,
        string $filename,
        string $pdfContent,
        string $introductionComment,
        string $username,
        string $iconUrl,
    ): string {
        $stage = 'slack_upload_url';

        try {
            [$uploadUrl, $fileId] = $this->requestUploadUrl(
                $filename,
                strlen($pdfContent),
            );

            $stage = 'slack_file_upload';
            $this->uploadFileContent($uploadUrl, $pdfContent);

            $stage = 'slack_file_share';

            return $this->completeUpload(
                $fileId,
                $filename,
                $channelId,
                $introductionComment,
                $username,
                $iconUrl,
            );
        } catch (SlackRequestException $exception) {
            $exception->stage = $stage;

            throw $exception;
        }
    }

    /**
     * @return array{0: string, 1: string} 0: upload_url, 1: file_id
     */
    private function requestUploadUrl(string $filename, int $length): array
    {
        try {
            $response = $this->httpClient->request(
                'POST',
                self::UPLOAD_URL_ENDPOINT,
                [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->botToken,
                    ],
                    'multipart' => [
                        ['name' => 'filename', 'contents' => $filename],
                        [
                            'name' => 'length',
                            'contents' => (string) $length,
                        ],
                    ],
                    'http_errors' => true,
                    'timeout' => self::TIMEOUT_SECONDS,
                ],
            );
        } catch (GuzzleException $exception) {
            $response = $exception;
        }

        $payload = $this->decodeSuccessfulResponse($response, 'Slack file upload request failed.');
        $uploadUrl = $payload['upload_url'] ?? null;
        $fileId = $payload['file_id'] ?? null;

        if (
            !is_string($uploadUrl)
            || $uploadUrl === ''
            || !is_string($fileId)
            || $fileId === ''
        ) {
            throw new SlackRequestException('Slack API response was invalid.');
        }

        return [$uploadUrl, $fileId];
    }

    private function uploadFileContent(
        string $uploadUrl,
        string $pdfContent,
    ): void {
        $hasRequestFailed = false;

        try {
            $response = $this->httpClient->request(
                'POST',
                $uploadUrl,
                [
                    'headers' => [
                        'Content-Type' => 'application/octet-stream',
                    ],
                    'body' => $pdfContent,
                    'http_errors' => true,
                    'timeout' => self::TIMEOUT_SECONDS,
                ],
            );
        } catch (GuzzleException $exception) {
            $hasRequestFailed = true;
            $response = $exception instanceof RequestException
                ? $exception->getResponse()
                : null;
        }

        $statusCode = $response?->getStatusCode();

        if ($hasRequestFailed || $statusCode < 200 || $statusCode >= 300) {
            $failure = new SlackRequestException('Slack file upload failed.');
            $failure->reason = $statusCode === null ? 'request_failed' : 'http_' . $statusCode;

            throw $failure;
        }
    }

    private function completeUpload(
        string $fileId,
        string $title,
        string $channelId,
        string $introductionComment,
        string $username,
        string $iconUrl,
    ): string {
        try {
            $filesParameter = json_encode(
                [['id' => $fileId, 'title' => $title]],
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            $failure = new SlackRequestException('Slack file share failed.');
            $failure->reason = 'request_encoding_failed';

            throw $failure;
        }

        try {
            $response = $this->httpClient->request(
                'POST',
                self::COMPLETE_UPLOAD_ENDPOINT,
                [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->botToken,
                    ],
                    'multipart' => [
                        [
                            'name' => 'files',
                            'contents' => $filesParameter,
                        ],
                        [
                            'name' => 'channel_id',
                            'contents' => $channelId,
                        ],
                        [
                            'name' => 'initial_comment',
                            'contents' => $introductionComment,
                        ],
                        ['name' => 'username', 'contents' => $username],
                        ['name' => 'icon_url', 'contents' => $iconUrl],
                    ],
                    'http_errors' => true,
                    'timeout' => self::TIMEOUT_SECONDS,
                ],
            );
        } catch (GuzzleException $exception) {
            $response = $exception;
        }

        $payload = $this->decodeSuccessfulResponse($response, 'Slack file share failed.');
        $files = $payload['files'] ?? null;
        $sharedFileId = is_array($files) ? ($files[0]['id'] ?? null) : null;

        if (!is_string($sharedFileId) || $sharedFileId === '') {
            throw new SlackRequestException('Slack API response was invalid.');
        }

        return $sharedFileId;
    }

    /**
     * @param array<string, string> $payload
     */
    private function send(array $payload): string
    {
        try {
            $response = $this->httpClient->request(
                'POST',
                self::ENDPOINT,
                [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->botToken,
                    ],
                    'json' => $payload,
                    'http_errors' => true,
                    'timeout' => self::TIMEOUT_SECONDS,
                ],
            );
        } catch (GuzzleException $exception) {
            $response = $exception;
        }

        $responsePayload = $this->decodeSuccessfulResponse($response, 'Slack request failed.');
        $timestamp = $responsePayload['ts'] ?? null;

        if (!is_string($timestamp) || $timestamp === '') {
            throw new SlackRequestException('Slack API response was invalid.');
        }

        return $timestamp;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeSuccessfulResponse(
        ResponseInterface|GuzzleException $response,
        string $requestFailureMessage,
    ): array {
        $hasRequestFailed = $response instanceof GuzzleException;
        if ($hasRequestFailed) {
            $response = $response instanceof RequestException ? $response->getResponse() : null;
        }

        $responsePayload = null;

        try {
            if ($response !== null) {
                $responsePayload = json_decode(
                    (string) $response->getBody(),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
            }
        } catch (Throwable $exception) {
            if (!$hasRequestFailed) {
                if (!$exception instanceof JsonException) {
                    throw $exception;
                }

                throw new SlackRequestException('Slack API response was invalid.');
            }
        }

        if (
            $hasRequestFailed
            || !is_array($responsePayload)
            || ($responsePayload['ok'] ?? false) !== true
        ) {
            $failure = new SlackRequestException(
                $hasRequestFailed ? $requestFailureMessage : 'Slack API request failed.',
            );
            $apiError = $responsePayload['error'] ?? null;
            $statusCode = $response?->getStatusCode();
            $failure->reason = match (true) {
                in_array($apiError, self::SAFE_API_ERRORS, true) => $apiError,
                $statusCode === null => 'request_failed',
                $hasRequestFailed => 'http_' . $statusCode,
                default => 'api_request_failed',
            };

            throw $failure;
        }

        return $responsePayload;
    }
}
