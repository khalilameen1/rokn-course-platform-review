<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class ProjectEvaluationAttempt
{
    public const RECOVERY_DELAY_SECONDS = 100;

    /** @return array{version:int,status:string,request_id:string,queued_at:string,retry_count:int,retry_safe:bool} */
    public static function queued(): array
    {
        return [
            'version' => 1,
            'status' => 'queued',
            'request_id' => (string) Str::uuid(),
            'queued_at' => now()->toIso8601String(),
            'retry_count' => 0,
            'retry_safe' => false,
        ];
    }
}
