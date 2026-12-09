<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Slack;

use RuntimeException;

final class SlackRequestException extends RuntimeException
{
    public ?string $stage = null;
    public string $reason = 'invalid_response';
}
