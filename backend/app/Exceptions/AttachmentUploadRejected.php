<?php

declare(strict_types=1);

namespace App\Exceptions;

use UnexpectedValueException;

final class AttachmentUploadRejected extends UnexpectedValueException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function unsupported(): self
    {
        return new self('unsupported', 'Unsupported AI attachment type.');
    }

    public static function stagingLimit(): self
    {
        return new self('limit_reached', 'AI attachment staging limit reached.');
    }

    public static function allocationPending(): self
    {
        return new self('allocation_pending', 'The project file is still being stored.');
    }

    public static function identityConflict(): self
    {
        return new self('identity_conflict', 'AI upload id was reused for different content.');
    }
}
