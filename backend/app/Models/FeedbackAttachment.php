<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FeedbackAttachment extends Model
{
    public const SCAN_SANITIZED = 'sanitized';

    protected $fillable = [
        'feedback_report_id', 'support_case_message_id', 'disk', 'path',
        'mime_type', 'size_bytes', 'width', 'height', 'sha256', 'scan_status',
    ];

    public function isSanitized(): bool
    {
        return $this->getAttribute('scan_status') === self::SCAN_SANITIZED;
    }

    /** @param Builder<self> $query */
    public function scopeCustomerVisible(Builder $query): void
    {
        $query->where('scan_status', self::SCAN_SANITIZED)
            ->where(fn (Builder $audience) => $audience->whereNull('support_case_message_id')
                ->orWhereHas('message', fn (Builder $message) => $message->customerVisible()
                    ->whereColumn('support_case_messages.feedback_report_id', 'feedback_attachments.feedback_report_id')));
    }

    /** @return BelongsTo<FeedbackReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(FeedbackReport::class, 'feedback_report_id');
    }

    /** @return BelongsTo<SupportCaseMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(SupportCaseMessage::class, 'support_case_message_id');
    }
}
