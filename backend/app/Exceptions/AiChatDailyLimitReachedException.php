<?php

declare(strict_types=1);

namespace App\Exceptions;

final class AiChatDailyLimitReachedException extends \RuntimeException
{
    public const ERROR_CODE = 'chat_daily_limit_reached';
}
