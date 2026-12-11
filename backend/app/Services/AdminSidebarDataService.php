<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\AdminPermissionMatrix;
use App\Models\Contact;
use App\Models\FeedbackReport;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Schema;

final class AdminSidebarDataService
{
    public function __construct(
        private readonly AdminPermissionMatrix $permissions
    ) {}

    public function feedbackBadge(?User $user): ?string
    {
        return $this->badge($user, 'admin.feedback.index', 'feedback_reports', fn (): int => FeedbackReport::query()
            ->whereNotIn('status', SupportCaseService::CLOSED_STATUSES)
            ->count());
    }

    public function contactsBadge(?User $user): ?string
    {
        return $this->badge($user, 'admin.contacts.index', 'contacts', fn (): int => Contact::query()
            ->where('read', false)
            ->orWhere(function ($deletion): void {
                $deletion->where(function ($type): void {
                    $type->where('request_type', Contact::TYPE_ACCOUNT_DELETION)
                        ->orWhere('message', 'like', '[ACCOUNT_DELETION_REQUEST]%');
                })->where(function ($status): void {
                    $status->whereNull('resolution_status')
                        ->orWhereNotIn('resolution_status', [Contact::RESOLUTION_CLOSED, Contact::RESOLUTION_FULFILLED]);
                });
            })
            ->count());
    }

    private function badge(?User $user, string $route, string $table, Closure $readCount): ?string
    {
        if (! $user?->active || ! $this->permissions->allows($user, $route, 'GET')) {
            return null;
        }

        try {
            $count = Schema::hasTable($table) ? $readCount() : 0;
        } catch (\Throwable $exception) {
            // A temporarily unavailable store must not take down navigation.
            report($exception);

            return null;
        }

        return $count > 99 ? '99+' : ($count ? (string) $count : null);
    }
}
