<?php

namespace App\Filament\Resources\FeedbackResource\Pages;

use App\Filament\Resources\ContactResource;
use App\Filament\Resources\FeedbackResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

final class ListFeedback extends ListRecords
{
    protected static string $resource = FeedbackResource::class;

    public function exportUrl(): string
    {
        return route('admin.feedback.export', array_filter($this->getTableFilterState('criteria') ?? [], fn ($value): bool => $value !== null && $value !== ''));
    }

    protected function getListeners(): array
    {
        $listeners = parent::getListeners();
        if (config('filament.broadcasting.echo')) {
            $listeners['echo-private:dashboard.feedback,.list.changed'] = '$refresh';
        }

        return $listeners;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inbox')->label('محادثات الطلاب')->icon('heroicon-o-chat-bubble-left-right')
                ->visible(fn (): bool => FeedbackResource::canViewAny() && filled(config('services.chatwoot.url')) && filled(config('services.chatwoot.account_id')))
                ->url(fn (): string => rtrim((string) config('services.chatwoot.url'), '/').'/app/accounts/'.(int) config('services.chatwoot.account_id').'/conversations')
                ->openUrlInNewTab(),
            Action::make('contacts')->label('رسائل الموقع وطلبات الحذف')->url(ContactResource::getUrl())->visible(ContactResource::canViewAny()),
            Action::make('export')->label('تصدير CSV')->url(fn (): string => $this->exportUrl())];
    }

    public function applyTableFilters(): void
    {
        $this->getTableFiltersForm()->getState();
        parent::applyTableFilters();
    }
}
