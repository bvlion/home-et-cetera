<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Mail;

use RuntimeException;

final class PdfConversionException extends RuntimeException
{
    public string $stage;
    public string $reason;
}
