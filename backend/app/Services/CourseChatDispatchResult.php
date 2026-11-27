<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CourseChatTurn;

final class CourseChatDispatchResult
{
    public const DAILY_LIMIT_MESSAGE = "استخدمت رسائل اليوم\nيمكنك إرسال رسائل جديدة غدًا";

    public function __construct(
        public readonly string $message,
        public readonly int $retryAfter,
        public readonly string $code,
        public readonly string $status = CourseChatTurn::FAILED,
    ) {}

    public static function queued(int $retryAfter): self
    {
        return new self("نجهز إجابتك الآن\nستظهر خلال لحظات", $retryAfter, 'chat_answer_in_progress', CourseChatTurn::QUEUED);
    }
}
